<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Repository\CoOwnerTableWriter;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Handles database persistence, table discovery, and dynamically bounded upserts for provisioned users.
 *
 * @package App\Core\Installer\Service
 */
class InitialUserTableWriter implements ResettableCacheInterface
{
    /** @var array<int, array<string, list<string>>> In-memory cache of detected table columns per connection. */
    private static array $tableColumnsCache = [];

    /** @var array<int, list<string>> Cached user tables list per connection. */
    private static array $resolvedUserTables = [];

    public static function resetMemoryState(): void
    {
        self::$tableColumnsCache = [];
        self::$resolvedUserTables = [];
    }

    /**
     * Clears in-memory caches across all connections.
     */
    public function resetCache(): void
    {
        self::resetMemoryState();
    }

    /**
     * Writes record data exclusively to the designated tier's user tables.
     *
     * @param PDO                  $pdo           Active connection.
     * @param string               $profileOrTier Target tier or installation profile.
     * @param array<string, mixed> $recordData    Prepared record attributes.
     * @return int Resolved or newly assigned user primary key ID.
     */
    public function writeToTierUserTable(PDO $pdo, string $profileOrTier, array $recordData): int
    {
        $username = (string) ($recordData['username'] ?? '');
        $tables = $this->resolveTablesForTier($pdo, $profileOrTier);

        $existingId = $username !== '' ? $this->findUserIdByUsername($pdo, $username, $tables) : null;
        if ($existingId !== null && !isset($recordData['id'])) {
            $recordData['id'] = $existingId;
        }

        $this->populateTablesWithRecord($pdo, $tables, $recordData);

        $fallbackId = $username !== '' ? $this->findUserIdByUsername($pdo, $username, $tables) : null;
        $finalId = $existingId ?? $fallbackId ?? (int) ($recordData['id'] ?? 0);
        $this->updateOwnershipAcrossTables($pdo, $tables, $finalId, $recordData);

        return $finalId;
    }

    /**
     * @param list<string> $tables
     * @param array<string, mixed> $recordData
     */
    private function populateTablesWithRecord(PDO $pdo, array $tables, array &$recordData): void
    {
        foreach ($tables as $table) {
            $this->executeUpsert($pdo, $table, $recordData);
            if (!isset($recordData['id'])) {
                $insertedId = (int) $pdo->lastInsertId();
                if ($insertedId > 0) {
                    $recordData['id'] = $insertedId;
                }
            }
        }
    }

    /**
     * @param list<string> $tables
     * @param array<string, mixed> $recordData
     */
    private function updateOwnershipAcrossTables(PDO $pdo, array $tables, int $finalId, array $recordData): void
    {
        if ($finalId <= 0 || (!empty($recordData['owner']) && (int) $recordData['owner'] !== 0)) {
            return;
        }

        foreach ($tables as $table) {
            $quotedTable = SqlIdentifierValidator::quote($table);
            try {
                $upd = $pdo->prepare("UPDATE {$quotedTable} SET `owner` = :owner_id WHERE `id` = :id");
                $upd->execute([':owner_id' => $finalId, ':id' => $finalId]);
                $upd->closeCursor();
                (new CoOwnerTableWriter($pdo))->replaceForRecordsTable($table, $finalId, [$finalId]);
            } catch (\Exception $e) {
                error_log('Owner update failed: ' . $e->getMessage());
            }
        }
    }

    /**
     * Looks up user ID by unique username across available or specified user tables.
     *
     * @param PDO               $pdo      Active connection.
     * @param string            $username Unique username to search for.
     * @param list<string>|null $tables   Optional table list restriction.
     * @return int|null User ID or null if not found.
     */
    public function findUserIdByUsername(PDO $pdo, string $username, ?array $tables = null): ?int
    {
        $targetTables = $tables ?? $this->resolveUserTables($pdo);
        foreach ($targetTables as $table) {
            $quotedTable = SqlIdentifierValidator::quote($table);
            try {
                $stmt = $pdo->prepare("SELECT `id` FROM {$quotedTable} WHERE `username` = :u LIMIT 1");
                $stmt->execute([':u' => $username]);
                $val = $stmt->fetchColumn();
                $stmt->closeCursor();
                if ($val !== false && is_numeric($val)) {
                    return (int) $val;
                }
            } catch (\Exception $e) {
                error_log('User lookup failed: ' . $e->getMessage());
            }
        }

        return null;
    }

    /**
     * Resolves the target user tables strictly for a specific profile or tier without cross-tier fallback.
     *
     * @param PDO    $pdo           Active connection.
     * @param string $profileOrTier Profile or tier identifier.
     * @return list<string> Target user tables existing in current database schema for the given tier.
     */
    public function resolveTablesForTier(PDO $pdo, string $profileOrTier): array
    {
        $tier = AppTier::tryFromProfile($profileOrTier) ?? AppTier::tryFrom(strtolower($profileOrTier));
        if ($tier === null) {
            return [];
        }

        $candidate = $tier->usersTable();

        return $this->tableExists($pdo, $candidate) ? [$candidate] : [];
    }

    /**
     * Resolves target user tables present in current database schema.
     *
     * @param PDO $pdo Active connection.
     * @return list<string> Available user table names.
     */
    public function resolveUserTables(PDO $pdo): array
    {
        $connId = spl_object_id($pdo);
        if (isset(self::$resolvedUserTables[$connId])) {
            return self::$resolvedUserTables[$connId];
        }

        $tables = [];
        foreach (AppTier::allUsersTables(true) as $candidate) {
            if ($this->tableExists($pdo, $candidate)) {
                $tables[] = $candidate;
            }
        }

        return self::$resolvedUserTables[$connId] = $tables;
    }

    /**
     * Executes dynamically bounded upsert matching existing table columns.
     *
     * @param PDO                  $pdo   Active connection.
     * @param string               $table Table name.
     * @param array<string, mixed> $data  Record values.
     */
    public function executeUpsert(PDO $pdo, string $table, array $data): void
    {
        $quotedTable = SqlIdentifierValidator::quote($table);
        $tableCols = $this->getTableColumns($pdo, $table);
        if (!array_key_exists('email_verified_at', $data) && ((int) ($data['special_access'] ?? 1)) === 1) {
            $data['email_verified_at'] = $data['created_at'] ?? date('Y-m-d H:i:s');
        }
        unset($data['co_owners']);
        $payload = array_intersect_key($data, array_flip($tableCols));
        if (empty($payload)) {
            return;
        }

        $isMysql = ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'mysql';
        $cols = array_keys($payload);
        $quotedCols = array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $cols);
        $placeholders = array_map(
            static fn(string $c): string => ':' . SqlIdentifierValidator::assertIdentifier($c),
            $cols
        );

        if ($isMysql) {
            $updateClauses = [];
            foreach ($cols as $col) {
                if ($col !== 'id' && $col !== 'created_by' && $col !== 'created_at') {
                    $qCol = SqlIdentifierValidator::quote($col);
                    $updateClauses[] = "{$qCol} = VALUES({$qCol})";
                }
            }
            $sql = sprintf(
                'INSERT INTO %s (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s',
                $quotedTable,
                implode(', ', $quotedCols),
                implode(', ', $placeholders),
                implode(', ', $updateClauses)
            );
        } else {
            $sql = sprintf(
                'INSERT OR REPLACE INTO %s (%s) VALUES (%s)',
                $quotedTable,
                implode(', ', $quotedCols),
                implode(', ', $placeholders)
            );
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($payload);
        $stmt->closeCursor();
    }

    /**
     * Returns list of column names for a given table.
     *
     * @param PDO    $pdo   Active connection.
     * @param string $table Table name.
     * @return list<string> Column list.
     */
    public function getTableColumns(PDO $pdo, string $table): array
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($table, 'table');
        $connId = spl_object_id($pdo);
        if (isset(self::$tableColumnsCache[$connId][$safeTable])) {
            return self::$tableColumnsCache[$connId][$safeTable];
        }

        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $pdo->query("PRAGMA table_info('{$safeTable}')");
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            if ($stmt !== false) {
                $stmt->closeCursor();
            }
            return self::$tableColumnsCache[$connId][$safeTable] = array_map(
                static fn(array $r): string => (string) $r['name'],
                $rows
            );
        }

        $quotedTable = SqlIdentifierValidator::quote($safeTable);
        $stmt = $pdo->query("SHOW COLUMNS FROM {$quotedTable}");
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        if ($stmt !== false) {
            $stmt->closeCursor();
        }
        return self::$tableColumnsCache[$connId][$safeTable] = array_map(
            static fn(array $r): string => (string) $r['Field'],
            $rows
        );
    }

    /**
     * Checks if a base table exists in active connection.
     *
     * @param PDO    $pdo       Active connection.
     * @param string $tableName Table name.
     * @return bool True if table exists.
     */
    public function tableExists(PDO $pdo, string $tableName): bool
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :tbl");
            $stmt->execute([':tbl' => $tableName]);
            $exists = (bool) $stmt->fetchColumn();
            $stmt->closeCursor();
            return $exists;
        }

        $stmt = $pdo->prepare(
            'SELECT 1 FROM information_schema.TABLES ' .
            "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME = :tbl"
        );
        $stmt->execute([':tbl' => $tableName]);
        $exists = (bool) $stmt->fetchColumn();
        $stmt->closeCursor();
        return $exists;
    }
}
