<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Domain\Repository\AuditMaintenanceRepositoryInterface;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * Infrastructure SQL repository for audit log retention pruning, signed checkpoints, and hash-chain inspection.
 */
final readonly class SqlAuditMaintenanceRepository implements AuditMaintenanceRepositoryInterface
{
    private const int DELETE_BATCH_SIZE = 1000;
    private const int MAX_DELETE_BATCHES = 1000;
    private const string PREFIX_CONTEXT = 'table_prefix';
    private const string CHECKPOINT_TABLE = 'core_audit_chain_checkpoints';

    private string $prefix;

    public function __construct(
        private PDO $pdo,
        ?string $prefix = null
    ) {
        $resolvedPrefix = $prefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->prefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, self::PREFIX_CONTEXT);
    }

    /** {@inheritdoc} */
    public function pruneTable(
        string $table,
        string $cutoffDate,
        ?string $prefixOverride = null,
        ?int $maxId = null,
    ): int {
        $validTable = SqlIdentifierValidator::assertWhitelisted($table, self::ALLOWED_PRUNE_TABLES);
        $effectivePrefix = $this->resolvePrefix($prefixOverride);
        $quotedTable = SqlIdentifierValidator::quote($effectivePrefix . $validTable);
        $totalDeleted = 0;
        if (
            in_array($validTable, self::SYNC_TRANSPORT_TABLES, true)
            && !SqlTableSchemaHelper::tableExists($this->pdo, $effectivePrefix . $validTable)
        ) {
            return 0;
        }

        try {
            $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
            $sql = $this->buildPruneSql($validTable, $quotedTable, $isSqlite, $maxId !== null);
            $params = [':cutoff' => $cutoffDate];
            if ($maxId !== null) {
                $params[':max_id'] = $maxId;
            }
            $batches = 0;

            do {
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute($params);
                $deleted = $stmt->rowCount();
                $totalDeleted += $deleted;
                $batches++;
            } while ($deleted === self::DELETE_BATCH_SIZE && $batches < self::MAX_DELETE_BATCHES);
        } catch (PDOException $e) {
            error_log('[SqlAuditMaintenanceRepository] Prune failed: ' . $e->getMessage());
        }

        return $totalDeleted;
    }

    /** {@inheritdoc} */
    public function fetchLatestHash(string $tableName, string $genesisHash, ?string $prefixOverride = null): string
    {
        $validTable = SqlIdentifierValidator::assertWhitelisted($tableName, self::ALLOWED_CHAIN_TABLES);
        $effectivePrefix = $this->resolvePrefix($prefixOverride);
        $quoted = SqlIdentifierValidator::quote($effectivePrefix . $validTable);

        try {
            $stmt = $this->pdo->query("SELECT `record_hash` FROM {$quoted} ORDER BY `id` DESC LIMIT 1");
            $hash = $stmt !== false ? $stmt->fetchColumn() : false;
            if (is_string($hash) && $hash !== '') {
                return $hash;
            }
            $cp = $this->fetchChainCheckpoint($validTable, $effectivePrefix);

            return $cp !== null ? $cp['last_pruned_hash'] : $genesisHash;
        } catch (PDOException $e) {
            error_log('[SqlAuditMaintenanceRepository] Fetch latest hash failed: ' . $e->getMessage());

            return $genesisHash;
        }
    }

    /** {@inheritdoc} */
    public function fetchChainRecords(
        string $tableName,
        int $limit,
        ?string $prefixOverride = null,
        int $afterId = 0,
    ): array {
        $validTable = SqlIdentifierValidator::assertWhitelisted($tableName, self::ALLOWED_CHAIN_TABLES);
        $effectivePrefix = $this->resolvePrefix($prefixOverride);
        $quoted = SqlIdentifierValidator::quote($effectivePrefix . $validTable);
        $payloadCol = $this->resolvePayloadColumn($validTable);
        $safeLimit = max(1, min(10000, $limit));

        $sql = "SELECT `id`, `module_name`, `record_id`, `actor_id`, `ip_address`, `request_id`,"
            . " `prev_hash`, `record_hash`, {$payloadCol} AS `payload`"
            . " FROM {$quoted} WHERE `id` > :after_id ORDER BY `id` ASC LIMIT :limit";

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':after_id', max(0, $afterId), PDO::PARAM_INT);
        $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** {@inheritdoc} */
    public function fetchPruneBoundary(
        string $tableName,
        string $cutoffDate,
        ?string $prefixOverride = null,
    ): ?array {
        $validTable = SqlIdentifierValidator::assertWhitelisted($tableName, self::ALLOWED_CHAIN_TABLES);
        $effectivePrefix = $this->resolvePrefix($prefixOverride);
        $quoted = SqlIdentifierValidator::quote($effectivePrefix . $validTable);

        try {
            $sql = "SELECT `id`, `record_hash` FROM {$quoted}"
                . " WHERE `created_at` < :cutoff AND `record_hash` IS NOT NULL AND `record_hash` != ''"
                . ' ORDER BY `id` DESC LIMIT 1';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':cutoff' => $cutoffDate]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || (int) ($row['id'] ?? 0) <= 0 || trim((string) ($row['record_hash'] ?? '')) === '') {
                return null;
            }

            return ['id' => (int) $row['id'], 'record_hash' => (string) $row['record_hash']];
        } catch (PDOException $e) {
            error_log('[SqlAuditMaintenanceRepository] Fetch prune boundary failed: ' . $e->getMessage());

            return null;
        }
    }

    /** {@inheritdoc} */
    public function saveChainCheckpoint(
        string $tableName,
        int $lastPrunedId,
        string $lastPrunedHash,
        string $checkpointHmac,
        ?string $prefixOverride = null,
    ): void {
        $validTable = SqlIdentifierValidator::assertWhitelisted($tableName, self::ALLOWED_CHAIN_TABLES);
        $effectivePrefix = $this->resolvePrefix($prefixOverride);
        $rawCpTable = $effectivePrefix . self::CHECKPOINT_TABLE;
        $quotedCp = SqlIdentifierValidator::quote($rawCpTable);

        try {
            $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
            if ($isSqlite) {
                $this->pdo->exec(
                    "CREATE TABLE IF NOT EXISTS {$quotedCp} ("
                    . '`table_name` VARCHAR(64) PRIMARY KEY, `last_pruned_id` INTEGER NOT NULL, '
                    . '`last_pruned_hash` VARCHAR(64) NOT NULL, `checkpoint_hmac` VARCHAR(64) NOT NULL, '
                    . '`updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP)'
                );
            }
            $sql = $isSqlite
                ? "INSERT OR REPLACE INTO {$quotedCp}"
                    . ' (`table_name`, `last_pruned_id`, `last_pruned_hash`, `checkpoint_hmac`)'
                    . ' VALUES (:t, :id, :h, :sig)'
                : "INSERT INTO {$quotedCp}"
                    . ' (`table_name`, `last_pruned_id`, `last_pruned_hash`, `checkpoint_hmac`)'
                    . ' VALUES (:t, :id, :h, :sig)'
                    . ' ON DUPLICATE KEY UPDATE `last_pruned_id` = VALUES(`last_pruned_id`),'
                    . ' `last_pruned_hash` = VALUES(`last_pruned_hash`),'
                    . ' `checkpoint_hmac` = VALUES(`checkpoint_hmac`)';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':t'   => $validTable,
                ':id'  => $lastPrunedId,
                ':h'   => $lastPrunedHash,
                ':sig' => $checkpointHmac,
            ]);
        } catch (PDOException $e) {
            error_log('[SqlAuditMaintenanceRepository] Save checkpoint failed: ' . $e->getMessage());
        }
    }

    /** {@inheritdoc} */
    public function fetchChainCheckpoint(string $tableName, ?string $prefixOverride = null): ?array
    {
        $validTable = SqlIdentifierValidator::assertWhitelisted($tableName, self::ALLOWED_CHAIN_TABLES);
        $rawCpTable = $this->resolvePrefix($prefixOverride) . self::CHECKPOINT_TABLE;
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $rawCpTable)) {
            return null;
        }
        $quotedCp = SqlIdentifierValidator::quote($rawCpTable);
        $checkpoint = null;

        try {
            $stmt = $this->pdo->prepare(
                "SELECT `last_pruned_id`, `last_pruned_hash`, `checkpoint_hmac` FROM {$quotedCp}"
                . ' WHERE `table_name` = :t LIMIT 1'
            );
            $stmt->execute([':t' => $validTable]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $checkpoint = [
                    'last_pruned_id'   => (int) $row['last_pruned_id'],
                    'last_pruned_hash' => (string) $row['last_pruned_hash'],
                    'checkpoint_hmac'  => (string) $row['checkpoint_hmac'],
                ];
            }
        } catch (PDOException $e) {
            error_log('[SqlAuditMaintenanceRepository] Fetch checkpoint failed: ' . $e->getMessage());
        }

        return $checkpoint;
    }

    private function resolvePrefix(?string $prefixOverride): string
    {
        return $prefixOverride === null
            ? $this->prefix
            : SqlIdentifierValidator::assertIdentifier($prefixOverride, self::PREFIX_CONTEXT);
    }

    private function buildPruneSql(
        string $validTable,
        string $quotedTable,
        bool $isSqlite,
        bool $boundMaxId,
    ): string {
        $batchSize = self::DELETE_BATCH_SIZE;
        $whereClause = match ($validTable) {
            'mod_user_sessions'       => '`ended_at` IS NOT NULL AND `created_at` < :cutoff',
            'core_sync_outbox'        => "`status` IN ('acked', 'completed') AND `created_at` < :cutoff",
            'core_sync_queue_records' => "`status` IN ('completed', 'skipped') AND `created_at` < :cutoff",
            'core_sync_inbox'         => '`applied_at` < :cutoff',
            default                   => '`created_at` < :cutoff',
        };
        if ($boundMaxId) {
            $whereClause .= ' AND `id` <= :max_id';
        }
        if ($isSqlite) {
            return "DELETE FROM {$quotedTable} WHERE `id` IN ("
                . "SELECT `id` FROM {$quotedTable} WHERE {$whereClause} LIMIT {$batchSize})";
        }

        return "DELETE FROM {$quotedTable} WHERE {$whereClause} LIMIT {$batchSize}";
    }

    private function resolvePayloadColumn(string $tableName): string
    {
        return match ($tableName) {
            'logs_audit_create_records' => '`payload`',
            'logs_audit_delete_records' => '`snapshot`',
            'logs_audit_update_records' =>
                "CONCAT(`field_key`, ':', IFNULL(`old_value`, ''), '->', IFNULL(`new_value`, ''))",
            default                     => "''",
        };
    }
}
