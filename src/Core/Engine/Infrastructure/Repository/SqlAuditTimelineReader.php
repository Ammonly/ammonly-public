<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\ApiFieldProjectionGuard;
use App\Core\Audit\Application\Service\AuditDataSanitizer;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * Queries, counts, and paginates audit timeline events directly in SQL, pushing profile field-level allowlists
 * (`field_key IN (...)`) and `ip_address` selection into SQL so unauthorized fields never leave MariaDB.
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
        private PDO $pdo, private AuditDataSanitizer $sanitizer, ?SqlAuditTimelineEnricher $enricher = null
    ) {
        $this->enricher = $enricher ?? new SqlAuditTimelineEnricher($this->pdo);
    }

    /** @param list<string>|null $readableFieldKeys @return list<array<string, mixed>> */
    public function getTimeline(
        string $moduleName, int $recordId, string $pfx, int $maxEvents = self::DEFAULT_UNPAGED_CAP,
        ?array $readableFieldKeys = null, bool $includeActorIp = true
    ): array {
        $limit = $maxEvents > 0 ? $maxEvents : self::DEFAULT_UNPAGED_CAP;
        return $this->getTimelinePage(
            $moduleName, $recordId, $pfx, 1, $limit, $readableFieldKeys, $includeActorIp
        )['events'];
    }

    /**
     * @param list<string>|null $readableFieldKeys
     * @return array{events: list<array<string, mixed>>, total_count: int}
     */
    public function getTimelinePage(
        string $moduleName, int $recordId, string $pfx, int $page = 1, int $limit = 20,
        ?array $readableFieldKeys = null, bool $includeActorIp = true
    ): array {
        $safeLimit = max(1, $limit);
        $offset = (max(1, $page) - 1) * $safeLimit;
        $qualified = $this->resolveQualifiedModuleName($moduleName, $pfx);
        $isSqlite = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $bucketExpr = $this->buildBucketExpr($isSqlite);
        $allowedFields = $readableFieldKeys !== null
            ? ApiFieldProjectionGuard::sanitizeReadableFieldList($readableFieldKeys) : null;

        $tables = [
            'create' => SqlIdentifierValidator::quote($pfx . 'logs_audit_create_records'),
            'update' => SqlIdentifierValidator::quote($pfx . 'logs_audit_update_records'),
            'delete' => SqlIdentifierValidator::quote($pfx . 'logs_audit_delete_records'),
        ];
        $counts = [
            'create' => $this->countSimpleEvents($tables['create'], $moduleName, $qualified, $recordId),
            'update' => $this->countUpdateGroups(
                $tables['update'], $moduleName, $qualified, $recordId, $bucketExpr, $allowedFields
            ),
            'delete' => $this->countSimpleEvents($tables['delete'], $moduleName, $qualified, $recordId),
        ];
        $totalCount = $counts['create'] + $counts['update'] + $counts['delete'];
        if ($totalCount === 0 || $offset >= $totalCount) {
            return ['events' => [], 'total_count' => $totalCount];
        }

        $scope = [
            'module' => $moduleName, 'qualified' => $qualified, 'recordId' => $recordId,
            'bucket' => $bucketExpr, 'pfx' => $pfx, 'isSqlite' => $isSqlite,
        ];
        $pageIndex = $this->fetchPageIndex($counts, $tables, $scope, $safeLimit, $offset, $allowedFields);
        if ($pageIndex === []) {
            return ['events' => [], 'total_count' => $totalCount];
        }

        $pageEvents = $this->hydratePageEvents($pageIndex, $scope, $allowedFields, $includeActorIp);

        return [
            'events'      => $pageEvents !== [] ? $this->enricher->enrich($pageEvents, $pfx) : [],
            'total_count' => $totalCount,
        ];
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

        return $this->executeCountQuery($sql, [
            ':module_name' => $moduleName, ':qualified_module' => $qualified, ':record_id' => $recordId,
        ]);
    }

    /** @param list<string>|null $allowedFields */
    private function countUpdateGroups(
        string $quotedTable, string $moduleName, string $qualified, int $recordId,
        string $bucketExpr, ?array $allowedFields
    ): int {
        if ($allowedFields === []) { return 0; }
        $params = [':module_name' => $moduleName, ':qualified_module' => $qualified, ':record_id' => $recordId];
        $fieldSql = $this->buildNamedFieldInClause('`field_key`', $allowedFields, ':cf_', $params);
        $sql = "SELECT COUNT(*) FROM (SELECT 1 FROM {$quotedTable}"
            . ' WHERE `module_name` IN (:module_name, :qualified_module) AND `record_id` = :record_id'
            . self::UPDATE_DIFF_COND . $fieldSql
            . " GROUP BY COALESCE(`actor_id`, -1), {$bucketExpr}) AS `audit_update_groups`";

        return $this->executeCountQuery($sql, $params);
    }

    /** @param array<string, mixed> $params */
    private function executeCountQuery(string $sql, array $params): int
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            return max(0, (int) $stmt->fetchColumn());
        } catch (Exception $e) {
            error_log($e->getMessage());
            return 0;
        }
    }

    /**
     * @param array<string, int> $counts
     * @param array<string, string> $tables
     * @param array<string, mixed> $scope
     * @param list<string>|null $allowedFields
     * @return list<array<string, mixed>>
     */
    private function fetchPageIndex(
        array $counts, array $tables, array $scope, int $limit, int $offset, ?array $allowedFields
    ): array {
        [$branches, $params] = [[], []];
        [$mod, $qmod, $rid, $bucket] = [$scope['module'], $scope['qualified'], $scope['recordId'], $scope['bucket']];
        if ($counts['create'] > 0) {
            $branches[] = "SELECT 'create' AS `event_type`, `id` AS `event_id`, `created_at` AS `event_at`,"
                . " COALESCE(`actor_id`, -1) AS `group_actor`, 0 AS `group_bucket` FROM {$tables['create']}"
                . ' WHERE `module_name` IN (:c_mod, :c_qmod) AND `record_id` = :c_rid';
            $params += [':c_mod' => $mod, ':c_qmod' => $qmod, ':c_rid' => $rid];
        }
        if ($counts['update'] > 0 && $allowedFields !== []) {
            $fSql = $this->buildNamedFieldInClause('`field_key`', $allowedFields, ':uf_', $params);
            $branches[] = "SELECT 'update' AS `event_type`, MAX(`id`) AS `event_id`, MAX(`created_at`) AS `event_at`,"
                . " COALESCE(`actor_id`, -1) AS `group_actor`, {$bucket} AS `group_bucket`"
                . " FROM {$tables['update']} WHERE `module_name` IN (:u_mod, :u_qmod) AND `record_id` = :u_rid"
                . self::UPDATE_DIFF_COND . $fSql . " GROUP BY COALESCE(`actor_id`, -1), {$bucket}";
            $params += [':u_mod' => $mod, ':u_qmod' => $qmod, ':u_rid' => $rid];
        }
        if ($counts['delete'] > 0) {
            $branches[] = "SELECT 'delete' AS `event_type`, `id` AS `event_id`, `created_at` AS `event_at`,"
                . " COALESCE(`actor_id`, -1) AS `group_actor`, 0 AS `group_bucket` FROM {$tables['delete']}"
                . ' WHERE `module_name` IN (:d_mod, :d_qmod) AND `record_id` = :d_rid';
            $params += [':d_mod' => $mod, ':d_qmod' => $qmod, ':d_rid' => $rid];
        }
        if ($branches === []) { return []; }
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

    /**
     * @param list<array<string, mixed>> $pageIndex
     * @param array<string, mixed>       $scope
     * @param list<string>|null          $allowedFields
     * @return list<array<string, mixed>>
     */
    private function hydratePageEvents(
        array $pageIndex, array $scope, ?array $allowedFields, bool $includeActorIp
    ): array {
        [$createIds, $deleteIds, $updatePairs] = [[], [], []];
        $pfx = (string) $scope['pfx'];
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
        $creates = $this->hydrateSimpleRows($pfx, 'create', $createIds, $allowedFields, $includeActorIp);
        $deletes = $this->hydrateSimpleRows($pfx, 'delete', $deleteIds, $allowedFields, $includeActorIp);
        $updates = $this->hydrateUpdateGroups($scope, $updatePairs, $allowedFields, $includeActorIp);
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
     * @param list<int>         $ids
     * @param list<string>|null $allowedFields
     * @return array<int, array<string, mixed>>
     */
    private function hydrateSimpleRows(
        string $pfx, string $action, array $ids, ?array $allowedFields, bool $includeActorIp
    ): array {
        if ($ids === []) {
            return [];
        }
        $isCreate = $action === 'create';
        $auditTable = SqlIdentifierValidator::quote(
            $pfx . ($isCreate ? 'logs_audit_create_records' : 'logs_audit_delete_records')
        );
        $usersTable = SqlIdentifierValidator::quote($pfx . 'mod_users_records');
        $jsonCol = $isCreate ? 'payload' : 'snapshot';
        $ipExpr = $includeActorIp ? 'a.`ip_address`' : 'NULL AS `ip_address`';
        $ph = implode(', ', array_fill(0, count($ids), '?'));
        $sql = "SELECT a.`id`, a.`module_name`, a.`record_id`, a.`{$jsonCol}`, a.`actor_id`, {$ipExpr},"
            . " a.`created_at`, u.`username` AS `actor_username` FROM {$auditTable} a"
            . " LEFT JOIN {$usersTable} u ON u.`id` = a.`actor_id` WHERE a.`id` IN ({$ph})";
        $allowMap = $allowedFields !== null ? array_fill_keys($allowedFields, true) : null;
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($ids);
            $map = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $map[(int) $row['id']] = $this->mapSimpleAuditRow($row, $action, $jsonCol, $allowMap, $includeActorIp);
            }

            return $map;
        } catch (Exception $e) {
            error_log($e->getMessage());
            return [];
        }
    }

    /**
     * @param array<string, mixed>    $row
     * @param array<string, bool>|null $allowMap
     * @return array<string, mixed>
     */
    private function mapSimpleAuditRow(
        array $row, string $action, string $jsonCol, ?array $allowMap, bool $includeActorIp
    ): array {
        $decoded = is_string($row[$jsonCol] ?? null) ? json_decode($row[$jsonCol], true) : null;
        $dataMap = is_array($decoded) ? $decoded : [];
        if ($allowMap !== null) {
            $dataMap = array_intersect_key($dataMap, $allowMap);
        }
        $entry = [
            'id' => "{$action}_" . $row['id'], 'action' => $action,
            'module_name' => (string) $row['module_name'], 'record_id' => (int) $row['record_id'],
            'actor_id' => $row['actor_id'] !== null ? (int) $row['actor_id'] : null,
            'actor_username' => $row['actor_username'] ?? 'System',
            'created_at' => (string) $row['created_at'], $jsonCol => $dataMap, 'changes' => [],
        ];
        if ($includeActorIp) {
            $entry['actor_ip'] = (string) ($row['ip_address'] ?? '');
        }
        return $entry;
    }

    /**
     * @param array<string, mixed>        $scope
     * @param list<array{0: int, 1: int}> $pairs
     * @param list<string>|null           $allowedFields
     * @return array<string, array<string, mixed>>
     */
    private function hydrateUpdateGroups(
        array $scope, array $pairs, ?array $allowedFields, bool $includeActorIp
    ): array {
        if ($pairs === [] || $allowedFields === []) {
            return [];
        }
        $pfx = (string) $scope['pfx'];
        $updateTable = SqlIdentifierValidator::quote($pfx . 'logs_audit_update_records');
        $usersTable = SqlIdentifierValidator::quote($pfx . 'mod_users_records');
        $bucketExpr = $this->buildBucketExpr((bool) $scope['isSqlite'], 'u');
        $ipExpr = $includeActorIp ? 'u.`ip_address`' : 'NULL AS `ip_address`';
        $pairClauses = [];
        $params = [(string) $scope['module'], (string) $scope['qualified'], (int) $scope['recordId']];
        $fieldSql = '';
        if ($allowedFields !== null) {
            $fieldSql = ' AND u.`field_key` IN (' . implode(', ', array_fill(0, count($allowedFields), '?')) . ')';
            array_push($params, ...$allowedFields);
        }
        foreach ($pairs as [$actor, $bucket]) {
            $pairClauses[] = "(COALESCE(u.`actor_id`, -1) = ? AND {$bucketExpr} = ?)";
            array_push($params, $actor, $bucket);
        }
        $sql = "SELECT u.`id`, u.`module_name`, u.`record_id`, u.`field_key`, u.`old_value`, u.`new_value`,"
            . " u.`actor_id`, {$ipExpr}, u.`created_at`, usr.`username` AS `actor_username`,"
            . " COALESCE(u.`actor_id`, -1) AS `group_actor`, {$bucketExpr} AS `group_bucket`"
            . " FROM {$updateTable} u LEFT JOIN {$usersTable} usr ON usr.`id` = u.`actor_id`"
            . ' WHERE u.`module_name` IN (?, ?) AND u.`record_id` = ?'
            . self::UPDATE_DIFF_COND_ALIASED . $fieldSql
            . ' AND (' . implode(' OR ', $pairClauses) . ') ORDER BY u.`id` DESC';
        try {
            $stmt = $this->pdo->prepare($sql);
            foreach ($params as $idx => $val) {
                $stmt->bindValue($idx + 1, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            $stmt->execute();
            $groups = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if (!$this->sanitizer->isSensitiveKey((string) $row['field_key'])
                    && (string) $row['old_value'] === (string) $row['new_value']) {
                    continue;
                }
                $key = (int) $row['group_actor'] . ':' . (int) $row['group_bucket'];
                $groups[$key] ??= $this->initUpdateGroup($row, $includeActorIp);
                $groups[$key]['changes'][] = [
                    'field_key' => (string) $row['field_key'], 'old_value' => $row['old_value'],
                    'new_value' => $row['new_value'],
                ];
            }
            return $groups;
        } catch (Exception $e) {
            error_log($e->getMessage());
            return [];
        }
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function initUpdateGroup(array $row, bool $includeActorIp): array
    {
        $actorId = $row['actor_id'] !== null ? (int) $row['actor_id'] : null;
        $group = [
            'id' => 'update_' . $row['id'], 'action' => 'update', 'module_name' => (string) $row['module_name'],
            'record_id' => (int) $row['record_id'], 'actor_id' => $actorId,
            'actor_username' => $row['actor_username'] ?? 'System', 'created_at' => (string) $row['created_at'],
            'changes' => [],
        ];
        if ($includeActorIp) {
            $group['actor_ip'] = (string) ($row['ip_address'] ?? '');
        }
        return $group;
    }

    /** @param list<string>|null $fields @param array<string, mixed> $params */
    private function buildNamedFieldInClause(
        string $columnExpr, ?array $fields, string $prefix, array &$params
    ): string {
        if ($fields === null) { return ''; }
        $placeholders = [];
        foreach (array_values($fields) as $idx => $fieldKey) {
            $placeholders[] = $ph = $prefix . $idx;
            $params[$ph] = $fieldKey;
        }
        return $placeholders === [] ? ' AND 1 = 0' : " AND {$columnExpr} IN (" . implode(', ', $placeholders) . ')';
    }

    private function resolveQualifiedModuleName(string $moduleName, string $pfx): string
    {
        $tier = AppTier::tryFromPrefix($pfx);
        return $tier !== null ? ($tier->value . '.' . $moduleName) : $moduleName;
    }
}
