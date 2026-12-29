<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Storage\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Storage\Domain\Repository\TierFileStorageRepositoryInterface;
use Error;
use Exception;
use PDO;

/**
 * SQL implementation of `TierFileStorageRepositoryInterface` backed by `{prefix}logs_audit_actions_records`.
 *
 * @package App\Core\Storage\Infrastructure\Repository
 */
final readonly class SqlTierFileStorageRepository implements TierFileStorageRepositoryInterface
{
    private const string TABLE_SUFFIX = 'logs_audit_actions_records';
    private const string AUDIT_SELECT_COLS = '`id`, `module_name`, `action_name`, `record_ids_json`, '
        . '`file_type`, `filename`, `physical_path`, `download_hash`, `is_downloaded`, `download_count`, '
        . '`downloaded_by_users`, `last_downloaded_at`, `actor_id`, `actor_tier_id`';
    private const string AUDIT_INSERT_COLS = '`module_name`, `action_name`, `record_ids_json`, `file_type`, '
        . '`filename`, `physical_path`, `download_hash`, `is_downloaded`, `download_count`, '
        . '`downloaded_by_users`, `actor_id`, `actor_tier_id`, `ip_address`, `request_id`';

    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function insertActionAuditRecord(
        string $tablePrefix,
        int $tierId,
        string $moduleName,
        string $actionName,
        array $recordIds,
        array $meta,
    ): int {
        $prefix = SqlIdentifierValidator::assertIdentifier($tablePrefix, 'table_prefix');
        $quotedTable = SqlIdentifierValidator::quote($prefix . self::TABLE_SUFFIX);

        try {
            $stmt = $this->pdo->prepare(
                "INSERT INTO {$quotedTable} (" . self::AUDIT_INSERT_COLS . ') '
                . 'VALUES (:mod, :act, :rids, :ftype, :fname, :path, :hash, 0, 0, :users, :actor, :tier, :ip, :req)'
            );
            $stmt->execute([
                ':mod'   => $moduleName,
                ':act'   => $actionName,
                ':rids'  => json_encode(array_values(array_map('intval', $recordIds)), JSON_THROW_ON_ERROR),
                ':ftype' => $meta['file_type'],
                ':fname' => $meta['filename'],
                ':path'  => $meta['physical_path'],
                ':hash'  => $meta['download_hash'],
                ':users' => '[]',
                ':actor' => $meta['actor_id'],
                ':tier'  => $tierId,
                ':ip'    => $meta['ip_address'],
                ':req'   => $meta['request_id'],
            ]);

            return (int) $this->pdo->lastInsertId();
        } catch (Exception $e) {
            error_log('Failed to log action execution: ' . $e->getMessage());

            return 0;
        }
    }

    /** @return array<string, mixed>|null */
    public function findByDownloadHash(string $tablePrefix, string $hash): ?array
    {
        if (preg_match('/^[a-f\d]{64}$/i', $hash) !== 1) {
            return null;
        }
        $prefix = SqlIdentifierValidator::assertIdentifier($tablePrefix, 'table_prefix');
        $quotedTable = SqlIdentifierValidator::quote($prefix . self::TABLE_SUFFIX);

        try {
            $stmt = $this->pdo->prepare(
                'SELECT ' . self::AUDIT_SELECT_COLS . " FROM {$quotedTable} WHERE `download_hash` = :hash LIMIT 1"
            );
            $stmt->execute([':hash' => $hash]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $row['tier_prefix'] = $prefix;

                return $row;
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public function recordDownloadAtomically(string $tablePrefix, string $hash, int $userId): ?array
    {
        if (preg_match('/^[a-f\d]{64}$/i', $hash) !== 1) {
            return null;
        }
        $prefix = SqlIdentifierValidator::assertIdentifier($tablePrefix, 'table_prefix');
        $quotedTable = SqlIdentifierValidator::quote($prefix . self::TABLE_SUFFIX);
        $driver = $this->resolvePdoDriver();
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $row = $this->lockAndUpdateDownloadRow($quotedTable, $prefix, $hash, $userId, $driver);
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $row;
        } catch (Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('Failed to record file download: ' . $e->getMessage());

            return null;
        } catch (Error $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return array<string, mixed>|null */
    private function lockAndUpdateDownloadRow(
        string $quotedTable,
        string $prefix,
        string $hash,
        int $userId,
        string $driver,
    ): ?array {
        $forUpdate = $driver === 'mysql' ? ' FOR UPDATE' : '';
        $tsExpr = $driver === 'sqlite' ? 'CURRENT_TIMESTAMP' : 'NOW(6)';
        $selectStmt = $this->pdo->prepare(
            'SELECT ' . self::AUDIT_SELECT_COLS
            . " FROM {$quotedTable} WHERE `download_hash` = :hash LIMIT 1{$forUpdate}"
        );
        $selectStmt->execute([':hash' => $hash]);
        $row = $selectStmt->fetch(PDO::FETCH_ASSOC);
        $selectStmt->closeCursor();
        if (!is_array($row)) {
            return null;
        }

        $row['tier_prefix'] = $prefix;
        $decoded = json_decode((string) ($row['downloaded_by_users'] ?? '[]'), true);
        $users = is_array($decoded) ? array_values(array_map('intval', $decoded)) : [];
        if ($userId > 0 && !in_array($userId, $users, true)) {
            $users[] = $userId;
        }
        $usersJson = json_encode($users, JSON_THROW_ON_ERROR);
        $newCount = ((int) ($row['download_count'] ?? 0)) + 1;

        $updateStmt = $this->pdo->prepare(
            "UPDATE {$quotedTable} SET `is_downloaded` = 1, `download_count` = :cnt, "
            . "`downloaded_by_users` = :users, `last_downloaded_at` = {$tsExpr} WHERE `id` = :id"
        );
        $updateStmt->execute([':cnt' => $newCount, ':users' => $usersJson, ':id' => (int) $row['id']]);
        $row['is_downloaded'] = 1;
        $row['download_count'] = $newCount;
        $row['downloaded_by_users'] = $usersJson;

        return $row;
    }

    private function resolvePdoDriver(): string
    {
        try {
            $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

            return is_string($driver) ? strtolower($driver) : '';
        } catch (Exception $e) {
            error_log('[SqlTierFileStorageRepository] Failed to detect PDO driver: ' . $e->getMessage());

            return '';
        }
    }
}
