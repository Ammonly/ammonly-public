<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;
use PDOException;

/**
 * Protects `origin = 'custom'` metadata catalog rows from being overwritten during declarative SQL sync
 * and stamps `origin` (`'core'` or `'extension'`) on newly inserted catalog records.
 */
final class CustomOriginMetadataGuard
{
    private const array ORIGIN_CATALOG_SUFFIXES = [
        'core_module_records', 'core_section_records', 'core_field_records', 'core_filter_records',
        'core_picklist_records', 'core_picklist_value_records', 'core_tag_records', 'core_uitype_records',
        'core_menu_records', 'core_widget_records', 'core_action_records', 'core_line_item_field_records',
    ];

    /** @var array<string, bool> */
    private array $originColumnCache = [];

    public function __construct(private readonly PDO $pdo) {}

    public function hasOriginColumn(string $tableName): bool
    {
        $lower = strtolower($tableName);
        if (!array_key_exists($lower, $this->originColumnCache)) {
            $this->originColumnCache[$lower] = SqlTableSchemaHelper::hasColumn($this->pdo, $lower, 'origin');
        }

        return $this->originColumnCache[$lower];
    }

    /**
     * @param array<string, bool> $existingTables
     * @return array<string, list<array<string, mixed>>>
     */
    public function snapshotCustomRows(string $prefix, array $existingTables): array
    {
        $snapshot = [];
        foreach (self::ORIGIN_CATALOG_SUFFIXES as $suffix) {
            $table = $prefix . $suffix;
            if (!isset($existingTables[$table]) || !$this->hasOriginColumn($table)) {
                continue;
            }
            $rows = $this->fetchRowsByOrigin($table, 'custom');
            if ($rows !== []) {
                $snapshot[$table] = $rows;
            }
        }

        return $snapshot;
    }

    public function protectStatement(string $sql, string $targetTable, string $driver): string
    {
        if (!$this->hasOriginColumn($targetTable)) {
            return $sql;
        }
        $rewritten = $sql;
        if (preg_match('/^\s*(?:UPDATE|DELETE\s+FROM)\s+/i', $sql) === 1
            && stripos($sql, ' WHERE ') !== false
            && stripos($sql, 'origin') === false
        ) {
            $rewritten = (string) preg_replace(
                '/\bWHERE\s+(.+)$/is',
                "WHERE (`origin` != 'custom' OR `origin` IS NULL) AND ($1)",
                $sql
            );
        } elseif ($driver !== 'sqlite'
            && preg_match('/^(.*?)\bON\s+DUPLICATE\s+KEY\s+UPDATE\s+(.+)$/is', $sql, $m) === 1
        ) {
            $guardedClause = preg_replace_callback(
                '/`?([a-z0-9_]+)`?\s*=\s*(VALUES\s*\(\s*`?[a-z0-9_]+`?\s*\))/i',
                static fn(array $cm): string => sprintf(
                    "`%s` = IF(`origin` = 'custom', `%s`, %s)",
                    $cm[1],
                    $cm[1],
                    $cm[2]
                ),
                trim($m[2])
            );
            $rewritten = rtrim($m[1]) . ' ON DUPLICATE KEY UPDATE ' . ($guardedClause ?? trim($m[2]));
        }

        return $rewritten;
    }

    /**
     * @param array<string, list<array<string, mixed>>> $snapshot
     * @param array<string, bool>                       $existingTables
     */
    public function restoreAndStampOrigin(
        string $prefix,
        array $snapshot,
        array $existingTables,
        string $defaultOrigin = 'core',
    ): void {
        foreach ($snapshot as $table => $rows) {
            foreach ($rows as $row) {
                $this->restoreSingleCustomRow($table, $row);
            }
        }
        $safeOrigin = in_array($defaultOrigin, ['core', 'extension', 'custom'], true) ? $defaultOrigin : 'core';
        foreach (self::ORIGIN_CATALOG_SUFFIXES as $suffix) {
            $table = $prefix . $suffix;
            if (!isset($existingTables[$table]) || !$this->hasOriginColumn($table)) {
                continue;
            }
            $qTable = SqlIdentifierValidator::quote($table);
            try {
                $stmt = $this->pdo->prepare(
                    "UPDATE {$qTable} SET `origin` = :orig WHERE `origin` IS NULL OR `origin` = ''"
                );
                $stmt->execute([':orig' => $safeOrigin]);
            } catch (PDOException $e) {
                error_log('[CustomOriginMetadataGuard] Origin stamp skipped: ' . $e->getMessage());
            }
        }
    }

    /** @return list<array<string, mixed>> */
    private function fetchRowsByOrigin(string $table, string $origin): array
    {
        $qTable = SqlIdentifierValidator::quote($table);
        $selectCols = SqlTableSchemaHelper::buildSelectColumnsSql($this->pdo, $table);
        try {
            $stmt = $this->pdo->prepare("SELECT {$selectCols} FROM {$qTable} WHERE `origin` = :orig");
            $stmt->execute([':orig' => $origin]);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[CustomOriginMetadataGuard] Snapshot skipped for ' . $table . ': ' . $e->getMessage());

            return [];
        }
    }

    /** @param array<string, mixed> $row */
    private function restoreSingleCustomRow(string $table, array $row): void
    {
        $cols = array_keys($row);
        if ($cols === [] || !isset($row['id'])) {
            return;
        }
        $qTable = SqlIdentifierValidator::quote($table);
        $qCols = implode(', ', array_map(SqlIdentifierValidator::quote(...), $cols));
        $placeholders = implode(', ', array_map(static fn(string $c): string => ':' . $c, $cols));
        $params = [];
        foreach ($row as $col => $val) {
            $params[':' . $col] = $val;
        }
        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $this->pdo->prepare("INSERT OR REPLACE INTO {$qTable} ({$qCols}) VALUES ({$placeholders})");
                $stmt->execute($params);

                return;
            }
            $updates = implode(', ', array_map(
                static fn(string $c): string => sprintf('`%s` = :%s', $c, $c),
                array_values(array_filter($cols, static fn(string $c): bool => $c !== 'id'))
            ));
            $stmt = $this->pdo->prepare(
                "INSERT INTO {$qTable} ({$qCols}) VALUES ({$placeholders}) ON DUPLICATE KEY UPDATE {$updates}"
            );
            $stmt->execute($params);
        } catch (PDOException $e) {
            error_log('[CustomOriginMetadataGuard] Restore skipped for ' . $table . ': ' . $e->getMessage());
        }
    }
}
