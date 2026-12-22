<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use PDO;
use PDOException;
use UnexpectedValueException;

/**
 * Verifies SQL backup snapshot integrity footers and declared table manifests before destructive restores.
 */
final readonly class BackupStreamIntegrityHelper
{
    public const string SNAPSHOT_HEADER_PREFIX = '-- Ammonly Database Backup';
    public const string SELECTIVE_HEADER_PREFIX = '-- Ammonly Selective Database Backup';
    public const string SNAPSHOT_FOOTER_MARKER = '-- Ammonly Database Backup COMPLETE';
    public const string TABLES_MANIFEST_PREFIX = '-- Ammonly Tables: ';
    private const int TAIL_CHUNK_BYTES = 16_384;
    private const int MAX_TAIL_SCAN_BYTES = 262_144;

    /** @param array<string, ?int> $tableCounts */
    public static function formatTablesManifestLine(array $tableCounts): string
    {
        $entries = [];
        foreach ($tableCounts as $tbl => $cnt) {
            if ($cnt !== null) {
                $entries[] = $tbl . '=' . $cnt;
            }
        }

        return self::TABLES_MANIFEST_PREFIX . implode(',', $entries) . "\n";
    }

    /**
     * @param resource $handle
     * @return array{0: bool, 1: array<string, int>}
     */
    public static function assertSnapshotIntegrity($handle, string $backupFilePath): array
    {
        $trimmed = is_string($firstLine = fgets($handle)) ? ltrim($firstLine, "\xEF\xBB\xBF") : '';
        $isFull = str_starts_with($trimmed, self::SNAPSHOT_HEADER_PREFIX);
        $expectedTables = [];
        if ($isFull || str_starts_with($trimmed, self::SELECTIVE_HEADER_PREFIX)) {
            $tail = self::readFooterTail($handle);
            if (!str_contains($tail, self::SNAPSHOT_FOOTER_MARKER)) {
                fclose($handle);
                throw new UnexpectedValueException(
                    "Database backup snapshot is truncated or missing completion footer: {$backupFilePath}"
                );
            }
            if (preg_match('/^-- Ammonly Tables:\s*(.+)$/m', $tail, $tm) === 1) {
                foreach (explode(',', trim($tm[1])) as $pair) {
                    if (preg_match('/^(\w+)=(\d+)$/', trim($pair), $pm) === 1) {
                        $expectedTables[$pm[1]] = (int) $pm[2];
                    }
                }
            }
        }
        rewind($handle);

        return [$isFull, $expectedTables];
    }

    /**
     * Scans backward from EOF up to 256 KiB so multi-tier 600+ table manifest lines (15-25 KiB+) are never truncated.
     *
     * @param resource $handle
     */
    private static function readFooterTail($handle): string
    {
        fseek($handle, 0, SEEK_END);
        $fileSize = max(0, (int) ftell($handle));
        $window = self::TAIL_CHUNK_BYTES;
        $tail = '';
        while (true) {
            $readFrom = max(0, $fileSize - $window);
            fseek($handle, $readFrom);
            $tail = (string) stream_get_contents($handle);
            $hasCompleteManifestLine = preg_match('/(?:^|\r?\n)-- Ammonly Tables:\s*.+/s', $tail) === 1;
            if ($hasCompleteManifestLine || $readFrom === 0 || $window >= self::MAX_TAIL_SCAN_BYTES) {
                break;
            }
            $window = min(self::MAX_TAIL_SCAN_BYTES, $window * 2);
        }

        return $tail;
    }

    /**
     * @param array<string, int>  $expectedTables
     * @param array<string, bool> $snapshotTables
     */
    public static function assertDeclaredTablesRestored(array $expectedTables, array $snapshotTables): void
    {
        if ($expectedTables === []) {
            return;
        }
        $missing = array_diff(array_keys($expectedTables), array_keys($snapshotTables));
        if ($missing !== []) {
            throw new UnexpectedValueException(
                'Backup snapshot is missing declared table(s): ' . implode(', ', $missing)
            );
        }
    }

    /**
     * Fails closed when any restored table cannot be queried or holds a row count different from the snapshot footer.
     *
     * @param array<string, int> $expectedTables
     */
    public static function assertDeclaredRowCountsRestored(PDO $pdo, array $expectedTables): void
    {
        $mismatches = [];
        foreach ($expectedTables as $table => $declared) {
            $name = (string) $table;
            $restored = self::queryRestoredRowCount($pdo, $name);
            if ($restored === null) {
                $mismatches[] = sprintf('%s (declared %d, table query failed)', $name, $declared);
            } elseif ($restored !== $declared) {
                $mismatches[] = sprintf('%s (declared %d, restored %d)', $name, $declared, $restored);
            }
        }
        if ($mismatches !== []) {
            throw new UnexpectedValueException(
                'Backup snapshot restored unexpected row counts: ' . implode(', ', $mismatches)
            );
        }
    }

    private static function queryRestoredRowCount(PDO $pdo, string $tableName): ?int
    {
        try {
            $stmt = $pdo->query('SELECT COUNT(*) FROM ' . SqlIdentifierValidator::quote($tableName));
            $val = $stmt !== false ? $stmt->fetchColumn() : false;

            return ($val !== false && is_numeric($val)) ? (int) $val : null;
        } catch (PDOException $e) {
            error_log('[BackupStreamIntegrityHelper] Row count probe failed: ' . $e->getMessage());

            return null;
        }
    }
}
