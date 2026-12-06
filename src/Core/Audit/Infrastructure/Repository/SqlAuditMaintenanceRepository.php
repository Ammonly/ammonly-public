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
 * Infrastructure SQL repository for audit log retention pruning and cryptographic hash-chain inspection.
 *
 * @package App\Core\Audit\Infrastructure\Repository
 */
final readonly class SqlAuditMaintenanceRepository implements AuditMaintenanceRepositoryInterface
{
    private const int DELETE_BATCH_SIZE = 1000;
    private const int MAX_DELETE_BATCHES = 1000;
    private const string PREFIX_CONTEXT = 'table_prefix';

    private string $prefix;

    public function __construct(
        private PDO $pdo,
        ?string $prefix = null
    ) {
        $resolvedPrefix = $prefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->prefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, self::PREFIX_CONTEXT);
    }

    /** {@inheritdoc} */
    public function pruneTable(string $table, string $cutoffDate, ?string $prefixOverride = null): int
    {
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
            $sql = $this->buildPruneSql($validTable, $quotedTable, $isSqlite);
            $batches = 0;

            do {
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute([':cutoff' => $cutoffDate]);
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

            return is_string($hash) && $hash !== '' ? $hash : $genesisHash;
        } catch (PDOException $e) {
            error_log('[SqlAuditMaintenanceRepository] Fetch latest hash failed: ' . $e->getMessage());

            return $genesisHash;
        }
    }

    /** {@inheritdoc} */
    public function fetchChainRecords(string $tableName, int $limit, ?string $prefixOverride = null): array
    {
        $validTable = SqlIdentifierValidator::assertWhitelisted($tableName, self::ALLOWED_CHAIN_TABLES);
        $effectivePrefix = $this->resolvePrefix($prefixOverride);
        $quoted = SqlIdentifierValidator::quote($effectivePrefix . $validTable);
        $payloadCol = $this->resolvePayloadColumn($validTable);
        $safeLimit = max(1, min(10000, $limit));

        $sql = "SELECT `id`, `module_name`, `record_id`, `actor_id`, `ip_address`, `request_id`,"
            . " `prev_hash`, `record_hash`, {$payloadCol} AS `payload`"
            . " FROM {$quoted} ORDER BY `id` ASC LIMIT :limit";

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':limit', $safeLimit, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function resolvePrefix(?string $prefixOverride): string
    {
        if ($prefixOverride === null) {
            return $this->prefix;
        }

        return SqlIdentifierValidator::assertIdentifier($prefixOverride, self::PREFIX_CONTEXT);
    }

    private function buildPruneSql(string $validTable, string $quotedTable, bool $isSqlite): string
    {
        $batchSize = self::DELETE_BATCH_SIZE;
        $whereClause = match ($validTable) {
            'mod_user_sessions'       => '`ended_at` IS NOT NULL AND `created_at` < :cutoff',
            'core_sync_outbox'        => "`status` IN ('acked', 'completed') AND `created_at` < :cutoff",
            'core_sync_queue_records' => "`status` IN ('completed', 'skipped') AND `created_at` < :cutoff",
            'core_sync_inbox'         => '`applied_at` < :cutoff',
            default                   => '`created_at` < :cutoff',
        };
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
