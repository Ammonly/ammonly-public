<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Vault\Application\Policy\OnDemandAuditRedactionPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * SQL Implementation of SyncAuditRepositoryInterface persisting sync logs onto participating tier tables.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlSyncAuditRepository implements SyncAuditRepositoryInterface
{
    private const string TABLE_MONITOR = 'mod_sync_monitor_records';
    private const string TABLE_QUEUE = 'core_sync_queue_records';

    public function __construct(
        private PDO $pdo
    ) {
    }

    /**
     * Persists a tier-local inbound synchronization audit row directly onto `$tier`'s monitor table.
     *
     * @param array<string, mixed> $entry
     */
    public static function recordLocalTierEvent(PDO $pdo, AppTier $tier, array $entry): void
    {
        $table = $tier->moduleTable('sync_monitor');
        if (!SqlTableSchemaHelper::tableExists($pdo, $table)) {
            return;
        }
        $traceId = trim((string) ($entry['trace_id'] ?? ''));
        if ($traceId === '') {
            $traceId = bin2hex(random_bytes(16));
        }
        if (self::hasTraceInTable($pdo, $table, $traceId)) {
            return;
        }
        $prepared = self::prepareEntryForPrefix($pdo, $tier->prefix(), $entry, $traceId);
        self::insertIntoMonitorTable($pdo, $table, $prepared);
    }

    public function log(array $entry): int
    {
        $tables = $this->resolveTargetTablesForEntry($entry);
        if ($tables === []) {
            return 0;
        }
        $rawTrace = trim((string) ($entry['trace_id'] ?? ''));
        $traceId = $rawTrace !== '' ? $rawTrace : bin2hex(random_bytes(16));
        $primaryId = 0;

        foreach ($tables as $index => $table) {
            if ($index > 0 && self::hasTraceInTable($this->pdo, $table, $traceId)) {
                continue;
            }
            $prefix = $this->extractPrefixFromTable($table);
            $prepared = self::prepareEntryForPrefix($this->pdo, $prefix, $entry, $traceId);
            $insertedId = self::insertIntoMonitorTable($this->pdo, $table, $prepared);
            if ($primaryId === 0 && $insertedId > 0) {
                $primaryId = $insertedId;
            }
        }

        return $primaryId;
    }

    public function findById(int $id): ?array
    {
        $table = $this->resolvePreferredMonitorTable();
        if ($table === null) {
            return null;
        }
        $quoted = SqlIdentifierValidator::quote($table);

        try {
            $sql = 'SELECT `id`, `trace_id`, `profile_id`, `direction`, `source_tier`, `target_tier`, '
                . '`module_name`, `source_record_id`, `target_record_id`, `http_method`, `endpoint_url`, '
                . '`http_status`, `duration_ms`, `request_payload`, `response_payload`, `diff_summary`, '
                . "`status`, `created_at` FROM {$quoted} WHERE `id` = :id LIMIT 1";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log('[SqlSyncAuditRepository] findById failed: ' . $e->getMessage());

            return null;
        }
    }

    public function findRecentEvents(int $limit = 50): array
    {
        $table = $this->resolvePreferredMonitorTable();
        if ($table === null) {
            return [];
        }
        $quoted = SqlIdentifierValidator::quote($table);

        try {
            $sql = 'SELECT `id`, `trace_id`, `profile_id`, `direction`, `source_tier`, `target_tier`, '
                . '`module_name`, `source_record_id`, `target_record_id`, `http_method`, `endpoint_url`, '
                . '`http_status`, `duration_ms`, `request_payload`, `response_payload`, `diff_summary`, '
                . "`status`, `created_at` FROM {$quoted} ORDER BY `id` DESC LIMIT :limit";
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlSyncAuditRepository] findRecentEvents failed: ' . $e->getMessage());

            return [];
        }
    }

    public function createEventsPaginator(int $page = 1, int $pageSize = 20): \Yiisoft\Data\Paginator\OffsetPaginator
    {
        $events = $this->findRecentEvents(500);
        $reader = new \Yiisoft\Data\Reader\Iterable\IterableDataReader($events);

        return (new \Yiisoft\Data\Paginator\OffsetPaginator($reader))
            ->withPageSize(max(1, $pageSize))
            ->withCurrentPage(max(1, $page));
    }

    public function getKpiSummary(): array
    {
        $table = $this->resolvePreferredMonitorTable();
        $queueTable = SyncTierTableResolver::resolveAccessibleTable($this->pdo, self::TABLE_QUEUE);
        $stats = $table !== null ? $this->fetchMonitorStats($table) : [];
        $pending = $queueTable !== null ? $this->fetchPendingQueueCount($queueTable) : 0;

        $total = (int) ($stats['total_calls'] ?? 0);
        $success = (int) ($stats['success_calls'] ?? 0);

        return [
            'total_calls'     => $total,
            'success_calls'   => $success,
            'failed_calls'    => (int) ($stats['failed_calls'] ?? 0),
            'skipped_calls'   => (int) ($stats['skipped_calls'] ?? 0),
            'avg_duration_ms' => (int) round((float) ($stats['avg_duration_ms'] ?? 0)),
            'success_rate'    => $total > 0 ? round(($success / $total) * 100, 1) : 100.0,
            'pending_queue'   => $pending,
        ];
    }

    private function resolvePreferredMonitorTable(): ?string
    {
        return SyncTierTableResolver::resolveAccessibleTable(
            $this->pdo,
            self::TABLE_MONITOR,
            SystemLevelResolver::resolveSessionLevel()
        );
    }

    /**
     * @param array<string, mixed> $entry
     * @return list<string>
     */
    private function resolveTargetTablesForEntry(array $entry): array
    {
        $tables = [];
        $primary = SyncTierTableResolver::resolveAccessibleTable($this->pdo, self::TABLE_MONITOR);
        if ($primary !== null) {
            $tables[] = $primary;
        }
        foreach ([$entry['source_tier'] ?? null, $entry['target_tier'] ?? null] as $rawTier) {
            $tier = self::resolveCanonicalTier($rawTier);
            $cand = $tier?->moduleTable('sync_monitor');
            if ($cand !== null && !in_array($cand, $tables, true)
                && SqlTableSchemaHelper::tableExists($this->pdo, $cand)
            ) {
                $tables[] = $cand;
            }
        }

        return $tables;
    }

    private static function resolveCanonicalTier(mixed $rawTier): ?AppTier
    {
        $clean = is_string($rawTier) ? strtolower(trim($rawTier)) : '';
        $mapped = match ($clean) {
            'crm'  => 'workspace',
            'shop' => 'cms',
            default => $clean,
        };

        return $mapped !== '' ? AppTier::tryFromProfile($mapped) : null;
    }

    private function extractPrefixFromTable(string $table): string
    {
        $pos = strpos($table, self::TABLE_MONITOR);

        return $pos !== false ? substr($table, 0, $pos) : '';
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private static function prepareEntryForPrefix(PDO $pdo, string $prefix, array $entry, string $traceId): array
    {
        $moduleName = (string) ($entry['module_name'] ?? 'tickets');
        $redact = $prefix !== '' && OnDemandAuditRedactionPolicy::shouldRedactForModule($pdo, $prefix, $moduleName);
        $entry['trace_id'] = $traceId;
        if (!$redact) {
            return $entry;
        }
        foreach (['request_payload', 'response_payload', 'diff_summary'] as $key) {
            if (($entry[$key] ?? null) !== null) {
                $raw = self::normalizeRedactionInput($entry[$key]);
                $entry[$key] = OnDemandAuditRedactionPolicy::redactSnapshotIfOnDemand($pdo, $prefix, $moduleName, $raw);
            }
        }

        return $entry;
    }

    /** @return array<string, mixed> */
    private static function normalizeRedactionInput(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    private static function hasTraceInTable(PDO $pdo, string $table, string $traceId): bool
    {
        try {
            $quoted = SqlIdentifierValidator::quote($table);
            $stmt = $pdo->prepare("SELECT 1 FROM {$quoted} WHERE `trace_id` = :tid LIMIT 1");
            $stmt->execute([':tid' => $traceId]);

            return $stmt->fetchColumn() !== false;
        } catch (PDOException $e) {
            error_log('[SqlSyncAuditRepository] hasTraceInTable failed: ' . $e->getMessage());

            return false;
        }
    }

    /** @param array<string, mixed> $entry */
    private static function insertIntoMonitorTable(PDO $pdo, string $table, array $entry): int
    {
        $quoted = SqlIdentifierValidator::quote($table);
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $nowExpr = $driver === 'sqlite' ? "datetime('now')" : 'NOW(6)';
        $sql = "INSERT INTO {$quoted}
            (`trace_id`, `profile_id`, `direction`, `source_tier`, `target_tier`,
             `module_name`, `source_record_id`, `target_record_id`, `http_method`,
             `endpoint_url`, `http_status`, `duration_ms`, `request_payload`,
             `response_payload`, `diff_summary`, `status`, `created_at`)
            VALUES
            (:tid, :pid, :dir, :st, :tt, :mod, :srid, :trid, :meth, :url, :stat, :dur, :req, :resp, :diff, :res,
             {$nowExpr})";

        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':tid'  => (string) ($entry['trace_id'] ?? bin2hex(random_bytes(16))),
                ':pid'  => $entry['profile_id'] ?? null,
                ':dir'  => $entry['direction'] ?? 'workspace_to_cms',
                ':st'   => $entry['source_tier'] ?? 'workspace',
                ':tt'   => $entry['target_tier'] ?? 'cms',
                ':mod'  => $entry['module_name'] ?? 'tickets',
                ':srid' => (int) ($entry['source_record_id'] ?? 0),
                ':trid' => isset($entry['target_record_id']) ? (int) $entry['target_record_id'] : null,
                ':meth' => $entry['http_method'] ?? 'POST',
                ':url'  => $entry['endpoint_url'] ?? '',
                ':stat' => isset($entry['http_status']) ? (int) $entry['http_status'] : 200,
                ':dur'  => (int) ($entry['duration_ms'] ?? 0),
                ':req'  => self::encodePayload($entry['request_payload'] ?? null),
                ':resp' => self::encodePayload($entry['response_payload'] ?? null),
                ':diff' => self::encodePayload($entry['diff_summary'] ?? null),
                ':res'  => $entry['status'] ?? 'success',
            ]);

            return (int) $pdo->lastInsertId();
        } catch (PDOException $e) {
            error_log('[SqlSyncAuditRepository] log failed: ' . $e->getMessage());

            return 0;
        }
    }

    private static function encodePayload(mixed $value): mixed
    {
        return is_array($value)
            ? json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : $value;
    }

    /** @return array<string, mixed> */
    private function fetchMonitorStats(string $table): array
    {
        $quoted = SqlIdentifierValidator::quote($table);
        try {
            $stmt = $this->pdo->query(
                'SELECT COUNT(*) AS total_calls, '
                . "SUM(CASE WHEN `status` = 'success' THEN 1 ELSE 0 END) AS success_calls, "
                . "SUM(CASE WHEN `status` = 'failed' THEN 1 ELSE 0 END) AS failed_calls, "
                . "SUM(CASE WHEN `status` = 'skipped' THEN 1 ELSE 0 END) AS skipped_calls, "
                . "AVG(`duration_ms`) AS avg_duration_ms FROM {$quoted}"
            );
            $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;

            return is_array($row) ? $row : [];
        } catch (PDOException $e) {
            error_log('[SqlSyncAuditRepository] fetchMonitorStats failed: ' . $e->getMessage());

            return [];
        }
    }

    private function fetchPendingQueueCount(string $queueTable): int
    {
        $quoted = SqlIdentifierValidator::quote($queueTable);
        try {
            $stmt = $this->pdo->query("SELECT COUNT(*) FROM {$quoted} WHERE `status` = 'pending'");

            return $stmt !== false ? (int) $stmt->fetchColumn() : 0;
        } catch (PDOException $e) {
            error_log('[SqlSyncAuditRepository] fetchPendingQueueCount failed: ' . $e->getMessage());

            return 0;
        }
    }
}
