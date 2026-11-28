<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Application\Service\AuditDataSanitizer;
use App\Core\Database\Security\SqlIdentifierValidator;
use Exception;
use PDO;

/**
 * Queries, counts, and paginates audit timeline events directly in SQL using COUNT(*) and
 * ORDER BY ... LIMIT :limit OFFSET :offset, hydrating only the requested page slice.
 */
final readonly class SqlAuditTimelineReader
{
    private const int DEFAULT_UNPAGED_CAP = 500;
    private const string UPDATE_DIFF_COND = " AND (COALESCE(`old_value`, '') != COALESCE(`new_value`, '')"
        . " OR `old_value` = '[REDACTED]')";
    private const string UPDATE_DIFF_COND_ALIASED = " AND (COALESCE(u.`old_value`, '') != COALESCE(u.`new_value`, '')"
        . " OR u.`old_value` = '[REDACTED]')";

    private SqlAuditTimelineEnricher $enricher;

    public function __construct(
        private PDO $pdo,
        private AuditDataSanitizer $sanitizer,
        ?SqlAuditTimelineEnricher $enricher = null,
    ) {
        $this->enricher = $enricher ?? new SqlAuditTimelineEnricher($this->pdo);
    }

    /** @return list<array<string, mixed>> */
    public function getTimeline(
        string $moduleName,
        int $recordId,
        string $pfx,
        int $maxEvents = self::DEFAULT_UNPAGED_CAP
    ): array {
        $limit = $maxEvents > 0 ? $maxEvents : self::DEFAULT_UNPAGED_CAP;

        return $this->getTimelinePage($moduleName, $recordId, $pfx, 1, $limit)['events'];
    }

    /**
     * Counts total timeline events via SQL COUNT(*) and fetches only the active page slice via
     * SQL ORDER BY ... LIMIT :limit OFFSET :offset before enriching user/profile labels.
     *
     * @return array{events: list<array<string, mixed>>, total_count: int}
     */
    public function getTimelinePage(
        string $moduleName, int $recordId, string $pfx, int $page = 1, int $limit = 20
    ): array {
        $safeLimit = max(1, $limit);
        $offset = (max(1, $page) - 1) * $safeLimit;
        $qualified = $this->resolveQualifiedModuleName($moduleName, $pfx);
        $isSqlite = $this->isSqliteDriver();
        $bucketExpr = $this->buildBucketExpr($isSqlite);

        $createTable = SqlIdentifierValidator::quote($pfx . 'logs_audit_create_records');
        $updateTable = SqlIdentifierValidator::quote($pfx . 'logs_audit_update_records');
        $deleteTable = SqlIdentifierValidator::quote($pfx . 'logs_audit_delete_records');

        $createCount = $this->countSimpleEvents($createTable, $moduleName, $qualified, $recordId);
        $updateCount = $this->countUpdateGroups($updateTable, $moduleName, $qualified, $recordId, $bucketExpr);
        $deleteCount = $this->countSimpleEvents($deleteTable, $moduleName, $qualified, $recordId);
        $totalCount = $createCount + $updateCount + $deleteCount;

        if ($totalCount === 0 || $offset >= $totalCount) {
            return ['events' => [], 'total_count' => $totalCount];
        }

        $pageIndex = $this->fetchPageIndex(
            ['create' => $createCount, 'update' => $updateCount, 'delete' => $deleteCount],
            ['create' => $createTable, 'update' => $updateTable, 'delete' => $deleteTable],
            ['module' => $moduleName, 'qualified' => $qualified, 'recordId' => $recordId, 'bucket' => $bucketExpr],
            $safeLimit,
            $offset
        );
        if ($pageIndex === []) {
            return ['events' => [], 'total_count' => $totalCount];
        }

        $pageEvents = $this->hydratePageEvents($pageIndex, $moduleName, $qualified, $recordId, $pfx, $isSqlite);

        return [
            'events'      => $pageEvents !== [] ? $this->enricher->enrich($pageEvents, $pfx) : [],
            'total_count' => $totalCount,
        ];
    }

    private function isSqliteDriver(): bool
    {
        return strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
    }

    private function buildBucketExpr(bool $isSqlite, string $alias = ''): string
    {
        $col = $alias !== '' ? "{$alias}.`created_at`" : '`created_at`';

        return $isSqlite
            ? "COALESCE(CAST(strftime('%s', {$col}) AS INTEGER) / 3, 0)"
            : "COALESCE(FLOOR(UNIX_TIMESTAMP({$col}) / 3), 0)";
    }

    private function countSimpleEvents(string $quotedTable, string $moduleName, string $qualified, int $recordId): int
    {
        $sql = "SELECT COUNT(*) FROM {$quotedTable}"
            . ' WHERE `module_name` IN (:module_name, :qualified_module) AND `record_id` = :record_id';
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':module_name'      => $moduleName,
                ':qualified_module' => $qualified,
                ':record_id'        => $recordId,
            ]);

            return max(0, (int) $stmt->fetchColumn());
        } catch (Exception $e) {
            error_log($e->getMessage());

            return 0;
        }
    }

    private function countUpdateGroups(
        string $quotedTable, string $moduleName, string $qualified, int $recordId, string $bucketExpr
    ): int {
        $sql = "SELECT COUNT(*) FROM (SELECT 1 FROM {$quotedTable}"
            . ' WHERE `module_name` IN (:module_name, :qualified_module) AND `record_id` = :record_id'
            . self::UPDATE_DIFF_COND . " GROUP BY COALESCE(`actor_id`, -1), {$bucketExpr}) AS `audit_update_groups`";
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':module_name' => $moduleName, ':qualified_module' => $qualified, ':record_id' => $recordId,
            ]);

            return max(0, (int) $stmt->fetchColumn());
        } catch (Exception $e) {
            error_log($e->getMessage());

            return 0;
        }
    }

    /**
     * @param array{create: int, update: int, delete: int}                                    $counts
     * @param array{create: string, update: string, delete: string}                           $tables
     * @param array{module: string, qualified: string, recordId: int, bucket: string}         $scope
     * @return list<array<string, mixed>>
     */
    private function fetchPageIndex(
        array $counts, array $tables, array $scope, int $limit, int $offset
    ): array {
        $branches = [];
        $params = [];
        $moduleName = $scope['module'];
        $qualified = $scope['qualified'];
        $recordId = $scope['recordId'];
        $bucketExpr = $scope['bucket'];

        if ($counts['create'] > 0) {
            $branches[] = "SELECT 'create' AS `event_type`, `id` AS `event_id`, `created_at` AS `event_at`,"
                . " COALESCE(`actor_id`, -1) AS `group_actor`, 0 AS `group_bucket` FROM {$tables['create']}"
                . ' WHERE `module_name` IN (:c_mod, :c_qmod) AND `record_id` = :c_rid';
            $params += [':c_mod' => $moduleName, ':c_qmod' => $qualified, ':c_rid' => $recordId];
        }
        if ($counts['update'] > 0) {
            $branches[] = "SELECT 'update' AS `event_type`, MAX(`id`) AS `event_id`, MAX(`created_at`) AS `event_at`,"
                . " COALESCE(`actor_id`, -1) AS `group_actor`, {$bucketExpr} AS `group_bucket`"
                . " FROM {$tables['update']} WHERE `module_name` IN (:u_mod, :u_qmod) AND `record_id` = :u_rid"
                . self::UPDATE_DIFF_COND . " GROUP BY COALESCE(`actor_id`, -1), {$bucketExpr}";
            $params += [':u_mod' => $moduleName, ':u_qmod' => $qualified, ':u_rid' => $recordId];
        }
        if ($counts['delete'] > 0) {
            $branches[] = "SELECT 'delete' AS `event_type`, `id` AS `event_id`, `created_at` AS `event_at`,"
                . " COALESCE(`actor_id`, -1) AS `group_actor`, 0 AS `group_bucket` FROM {$tables['delete']}"
                . ' WHERE `module_name` IN (:d_mod, :d_qmod) AND `record_id` = :d_rid';
            $params += [':d_mod' => $moduleName, ':d_qmod' => $qualified, ':d_rid' => $recordId];
        }

        $sql = 'SELECT `event_type`, `event_id`, `event_at`, `group_actor`, `group_bucket` FROM ('
            . implode(' UNION ALL ', $branches)
            . ') AS `timeline_events` ORDER BY `event_at` DESC, `event_id` DESC LIMIT :limit OFFSET :offset';
        try {
            $stmt = $this->pdo->prepare($sql);
            foreach ($params as $key => $value) {
                $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmt->execute();

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log($e->getMessage());

            return [];
        }
    }

    /** @param list<array<string, mixed>> $pageIndex @return list<array<string, mixed>> */
    private function hydratePageEvents(
        array $pageIndex, string $moduleName, string $qualified, int $recordId, string $pfx, bool $isSqlite
    ): array {
        $createIds = [];
        $deleteIds = [];
        $updatePairs = [];
        foreach ($pageIndex as $item) {
            $type = (string) ($item['event_type'] ?? '');
            if ($type === 'create') {
                $createIds[] = (int) $item['event_id'];
            } elseif ($type === 'delete') {
                $deleteIds[] = (int) $item['event_id'];
            } elseif ($type === 'update') {
                $updatePairs[] = [(int) $item['group_actor'], (int) $item['group_bucket']];
            }
        }
        $creates = $this->hydrateSimpleRows($pfx, 'create', $createIds);
        $deletes = $this->hydrateSimpleRows($pfx, 'delete', $deleteIds);
        $updates = $this->hydrateUpdateGroups($pfx, $moduleName, $qualified, $recordId, $updatePairs, $isSqlite);
        $events = [];
        foreach ($pageIndex as $item) {
            $resolved = match ((string) ($item['event_type'] ?? '')) {
                'create' => $creates[(int) $item['event_id']] ?? null,
                'delete' => $deletes[(int) $item['event_id']] ?? null,
                'update' => $updates[(int) $item['group_actor'] . ':' . (int) $item['group_bucket']] ?? null,
                default  => null,
            };
            if ($resolved !== null) {
                $events[] = $resolved;
            }
        }

        return $events;
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    private function hydrateSimpleRows(string $pfx, string $action, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $isCreate = $action === 'create';
        $auditTable = SqlIdentifierValidator::quote(
            $pfx . ($isCreate ? 'logs_audit_create_records' : 'logs_audit_delete_records')
        );
        $usersTable = SqlIdentifierValidator::quote($pfx . 'mod_users_records');
        $jsonCol = $isCreate ? 'payload' : 'snapshot';
        $ph = implode(', ', array_fill(0, count($ids), '?'));
        $sql = "SELECT a.`id`, a.`module_name`, a.`record_id`, a.`{$jsonCol}`, a.`actor_id`, a.`ip_address`,"
            . " a.`created_at`, u.`username` AS `actor_username` FROM {$auditTable} a"
            . " LEFT JOIN {$usersTable} u ON u.`id` = a.`actor_id` WHERE a.`id` IN ({$ph})";
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($ids);
            $map = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $decoded = is_string($row[$jsonCol] ?? null) ? json_decode($row[$jsonCol], true) : null;
                $map[(int) $row['id']] = [
                    'id'             => "{$action}_" . $row['id'],
                    'action'         => $action,
                    'module_name'    => (string) $row['module_name'],
                    'record_id'      => (int) $row['record_id'],
                    'actor_id'       => $row['actor_id'] !== null ? (int) $row['actor_id'] : null,
                    'actor_username' => $row['actor_username'] ?? 'System',
                    'actor_ip'       => (string) $row['ip_address'],
                    'created_at'     => (string) $row['created_at'],
                    $jsonCol         => is_array($decoded) ? $decoded : [],
                    'changes'        => [],
                ];
            }

            return $map;
        } catch (Exception $e) {
            error_log($e->getMessage());

            return [];
        }
    }

    /**
     * @param list<array{0: int, 1: int}> $pairs
     * @return array<string, array<string, mixed>>
     */
    private function hydrateUpdateGroups(
        string $pfx,
        string $moduleName,
        string $qualified,
        int $recordId,
        array $pairs,
        bool $isSqlite
    ): array {
        if ($pairs === []) {
            return [];
        }
        $updateTable = SqlIdentifierValidator::quote($pfx . 'logs_audit_update_records');
        $usersTable = SqlIdentifierValidator::quote($pfx . 'mod_users_records');
        $bucketExpr = $this->buildBucketExpr($isSqlite, 'u');

        $pairClauses = [];
        $params = [$moduleName, $qualified, $recordId];
        foreach ($pairs as [$actor, $bucket]) {
            $pairClauses[] = "(COALESCE(u.`actor_id`, -1) = ? AND {$bucketExpr} = ?)";
            $params[] = $actor;
            $params[] = $bucket;
        }

        $sql = 'SELECT u.`id`, u.`module_name`, u.`record_id`, u.`field_key`, u.`old_value`, u.`new_value`,'
            . " u.`actor_id`, u.`ip_address`, u.`created_at`, usr.`username` AS `actor_username`,"
            . " COALESCE(u.`actor_id`, -1) AS `group_actor`, {$bucketExpr} AS `group_bucket`"
            . " FROM {$updateTable} u LEFT JOIN {$usersTable} usr ON usr.`id` = u.`actor_id`"
            . ' WHERE u.`module_name` IN (?, ?) AND u.`record_id` = ?'
            . self::UPDATE_DIFF_COND_ALIASED
            . ' AND (' . implode(' OR ', $pairClauses) . ') ORDER BY u.`id` DESC';

        try {
            $stmt = $this->pdo->prepare($sql);
            foreach ($params as $idx => $value) {
                $stmt->bindValue($idx + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            $stmt->execute();
            $groups = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if (!$this->isChangedUpdateRow($row)) {
                    continue;
                }
                $key = (int) $row['group_actor'] . ':' . (int) $row['group_bucket'];
                $groups[$key] ??= $this->initUpdateGroup(
                    $row,
                    $row['actor_id'] !== null ? (int) $row['actor_id'] : null,
                    (string) $row['created_at']
                );
                $groups[$key]['changes'][] = [
                    'field_key' => (string) $row['field_key'],
                    'old_value' => $row['old_value'],
                    'new_value' => $row['new_value'],
                ];
            }

            return $groups;
        } catch (Exception $e) {
            error_log($e->getMessage());

            return [];
        }
    }

    /** @param array<string, mixed> $row */
    private function isChangedUpdateRow(array $row): bool
    {
        return $this->sanitizer->isSensitiveKey((string) $row['field_key'])
            || (string) $row['old_value'] !== (string) $row['new_value'];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function initUpdateGroup(array $row, ?int $actorId, string $createdAt): array
    {
        return [
            'id'             => 'update_' . $row['id'],
            'action'         => 'update',
            'module_name'    => (string) $row['module_name'],
            'record_id'      => (int) $row['record_id'],
            'actor_id'       => $actorId,
            'actor_username' => $row['actor_username'] ?? 'System',
            'actor_ip'       => (string) $row['ip_address'],
            'created_at'     => $createdAt,
            'changes'        => [],
        ];
    }

    private function resolveQualifiedModuleName(string $moduleName, string $pfx): string
    {
        return match ($pfx) {
            'p_'    => 'panel.' . $moduleName,
            'h_'    => 'helpdesk.' . $moduleName,
            'c_'    => 'crm.' . $moduleName,
            's_'    => 'shop.' . $moduleName,
            default => $moduleName,
        };
    }
}
