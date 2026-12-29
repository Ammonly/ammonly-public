<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL Implementation of SyncAuditRepositoryInterface.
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

    public function log(array $entry): int
    {
        $table = SyncTierTableResolver::resolveAccessibleTable($this->pdo, self::TABLE_MONITOR);
        if ($table === null) {
            return 0;
        }

        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $nowExpr = $driver === 'sqlite' ? 'datetime(\'now\')' : 'NOW(6)';

        $sql = "INSERT INTO `{$table}`
            (`trace_id`, `profile_id`, `direction`, `source_tier`, `target_tier`,
             `module_name`, `source_record_id`, `target_record_id`, `http_method`,
             `endpoint_url`, `http_status`, `duration_ms`, `request_payload`,
             `response_payload`, `diff_summary`, `status`, `created_at`)
            VALUES
            (:tid, :pid, :dir, :st, :tt, :mod, :srid, :trid, :meth, :url, :stat, :dur, :req, :resp, :diff, :res,
             {$nowExpr})";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':tid'  => $entry['trace_id'] ?? bin2hex(random_bytes(16)),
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
                ':req'  => $this->encodePayload($entry['request_payload'] ?? null),
                ':resp' => $this->encodePayload($entry['response_payload'] ?? null),
                ':diff' => $this->encodePayload($entry['diff_summary'] ?? null),
                ':res'  => $entry['status'] ?? 'success',
            ]);

            return (int) $this->pdo->lastInsertId();
        } catch (PDOException $e) {
            error_log('[SqlSyncAuditRepository] log failed: ' . $e->getMessage());

            return 0;
        }
    }

    public function findById(int $id): ?array
    {
        $table = SyncTierTableResolver::resolveAccessibleTable($this->pdo, self::TABLE_MONITOR);
        if ($table === null) {
            return null;
        }

        try {
            $sql = 'SELECT `id`, `trace_id`, `profile_id`, `direction`, `source_tier`, `target_tier`, '
                . '`module_name`, `source_record_id`, `target_record_id`, `http_method`, `endpoint_url`, '
                . '`http_status`, `duration_ms`, `request_payload`, `response_payload`, `diff_summary`, '
                . "`status`, `created_at` FROM `{$table}` WHERE `id` = :id LIMIT 1";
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
        $table = SyncTierTableResolver::resolveAccessibleTable($this->pdo, self::TABLE_MONITOR);
        if ($table === null) {
            return [];
        }

        try {
            $sql = 'SELECT `id`, `trace_id`, `profile_id`, `direction`, `source_tier`, `target_tier`, '
                . '`module_name`, `source_record_id`, `target_record_id`, `http_method`, `endpoint_url`, '
                . '`http_status`, `duration_ms`, `request_payload`, `response_payload`, `diff_summary`, '
                . "`status`, `created_at` FROM `{$table}` ORDER BY `id` DESC LIMIT :limit";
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
        $table = SyncTierTableResolver::resolveAccessibleTable($this->pdo, self::TABLE_MONITOR);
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

    private function encodePayload(mixed $value): mixed
    {
        return is_array($value)
            ? json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : $value;
    }

    /** @return array<string, mixed> */
    private function fetchMonitorStats(string $table): array
    {
        try {
            $stmt = $this->pdo->query(
                'SELECT COUNT(*) AS total_calls, '
                . "SUM(CASE WHEN `status` = 'success' THEN 1 ELSE 0 END) AS success_calls, "
                . "SUM(CASE WHEN `status` = 'failed' THEN 1 ELSE 0 END) AS failed_calls, "
                . "SUM(CASE WHEN `status` = 'skipped' THEN 1 ELSE 0 END) AS skipped_calls, "
                . "AVG(`duration_ms`) AS avg_duration_ms FROM `{$table}`"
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
        try {
            $stmt = $this->pdo->query("SELECT COUNT(*) FROM `{$queueTable}` WHERE `status` = 'pending'");

            return $stmt !== false ? (int) $stmt->fetchColumn() : 0;
        } catch (PDOException $e) {
            error_log('[SqlSyncAuditRepository] fetchPendingQueueCount failed: ' . $e->getMessage());

            return 0;
        }
    }
}
