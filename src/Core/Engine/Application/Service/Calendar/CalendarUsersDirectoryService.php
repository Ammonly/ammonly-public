<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Calendar;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Application\Dto\CalendarUsersQueryDto;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Scalable 1000+ user paginated calendar directory lookup, bounded event counters,
 * active/inactive optgroup classification, and picklist facet hydration.
 */
final readonly class CalendarUsersDirectoryService
{
    /**
     * @return array{
     *     current_user_id: int,
     *     active_filter_id: int|null,
     *     active_filter_name: string,
     *     users: list<array<string, mixed>>,
     *     pagination: array{page: int, limit: int, has_more: bool},
     *     facets: array{event_types: list<array<string, string>>, statuses: list<array<string, string>>}
     * }
     */
    public function listPaginatedUsers(
        PDO $pdo,
        ModuleMetadata $module,
        string $prefix,
        PermissionContext $context,
        PermissionGuard $guard,
        CalendarAccessScopeGuard $scopeGuard,
        CalendarUsersQueryDto $query,
    ): array {
        $filterId = $query->resolvedFilterId();
        $limit = $query->resolvedLimit();
        $page = $query->resolvedPage();
        $facets = $page === 1 ? $this->loadCalendarFacets($pdo) : ['event_types' => [], 'statuses' => []];
        $empty = [
            'current_user_id'    => $context->actorUserId,
            'active_filter_id'   => $filterId,
            'active_filter_name' => '',
            'users'              => [],
            'pagination'         => ['page' => $page, 'limit' => $limit, 'has_more' => false],
            'facets'             => $facets,
        ];

        $tableName = $module->tableName;
        $tableAlias = $module->tableAlias !== '' ? $module->tableAlias : 'cal';
        $validTable = $tableName !== ''
            && SqlIdentifierValidator::isValid($tableName)
            && SqlIdentifierValidator::isValid($tableAlias);
        if (!$validTable) {
            return $empty;
        }

        $scopedModule = $module->withTableAlias($tableAlias);
        $applyOwner = $guard->shouldApplyOwnerScope($scopedModule, $context);
        [$filterWhere, $filterParams, $filterName] = $scopeGuard->buildMandatoryCalendarWhere(
            $pdo, $scopedModule, $context, $applyOwner, $filterId
        );

        $userTable = "{$prefix}mod_users_records";
        $userCols = array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $userTable));
        $userParams = [];
        $userWhere = $this->buildBaseUserWhere($userCols);
        $companyOk = $this->appendHelpdeskUserCompanyWhere(
            $pdo, $prefix, $module->name, $context, $guard, $userWhere, $userParams
        );
        if (!$companyOk) {
            return ['active_filter_name' => $filterName] + $empty;
        }

        $this->appendUserSearchWhere($pdo, $query->resolvedSearch(), $userCols, $userWhere, $userParams);
        $pinnedIds = ($page === 1 && $query->resolvedSearch() === '')
            ? array_values(array_unique(array_filter([$context->actorUserId, ...$query->resolvedIncludeIds()])))
            : [];

        $rawRows = $this->fetchUserPageRows($pdo, $userTable, $userCols, $userWhere, $userParams, $pinnedIds, $query);
        $hasMore = count($rawRows) > $limit;
        $pageRows = array_slice($rawRows, 0, $limit);
        $countsByUser = $userCols !== []
            ? $this->fetchBoundedUserEventCounts(
                $pdo, $tableName, $tableAlias, $pageRows, $filterWhere, $filterParams, $query
            )
            : [];

        return [
            'current_user_id'    => $context->actorUserId,
            'active_filter_id'   => $filterId,
            'active_filter_name' => $filterName,
            'users'              => $this->formatUserRows($pageRows, $countsByUser, $context->actorUserId),
            'pagination'         => ['page' => $page, 'limit' => $limit, 'has_more' => $hasMore],
            'facets'             => $facets,
        ];
    }

    /**
     * @param list<string>         $userCols
     * @param array<string, mixed> $userParams
     * @param list<int>            $pinnedIds
     * @return list<array<string, mixed>>
     */
    private function fetchUserPageRows(
        PDO $pdo,
        string $userTable,
        array $userCols,
        string $userWhere,
        array $userParams,
        array $pinnedIds,
        CalendarUsersQueryDto $query,
    ): array {
        $safeUserTable = SqlIdentifierValidator::quote($userTable);
        $selectCols = ['`u`.`id`', '`u`.`username`', '`u`.`email`'];
        foreach (['first_name', 'last_name', 'c_cn', 'color', 'status', 'special_access'] as $optCol) {
            if (in_array($optCol, $userCols, true)) {
                $selectCols[] = "`u`.`{$optCol}`";
            }
        }
        $orderParts = [];
        if ($pinnedIds !== []) {
            $pinPh = [];
            foreach ($pinnedIds as $idx => $pid) {
                $ph = ':_cal_pin_' . $idx;
                $pinPh[] = $ph;
                $userParams[$ph] = $pid;
            }
            $orderParts[] = 'CASE WHEN `u`.`id` IN (' . implode(', ', $pinPh) . ') THEN 0 ELSE 1 END ASC';
        }
        if (in_array('status', $userCols, true)) {
            $orderParts[] = "CASE WHEN `u`.`status` = 'active' THEN 0 ELSE 1 END ASC";
        }
        $orderParts[] = '`u`.`username` ASC';

        $fetchLimit = $query->resolvedLimit() + 1;
        $offset = $query->resolvedOffset();
        $sql = 'SELECT ' . implode(', ', $selectCols)
            . " FROM {$safeUserTable} `u` WHERE {$userWhere}"
            . ' ORDER BY ' . implode(', ', $orderParts)
            . " LIMIT {$fetchLimit} OFFSET {$offset}";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($userParams);
        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param list<array<string, mixed>> $pageRows
     * @param array<string, mixed>       $filterParams
     * @return array<int, int>
     */
    private function fetchBoundedUserEventCounts(
        PDO $pdo,
        string $tableName,
        string $tableAlias,
        array $pageRows,
        string $filterWhere,
        array $filterParams,
        CalendarUsersQueryDto $query,
    ): array {
        if ($pageRows === []) {
            return [];
        }
        $params = $filterParams;
        $inPh = [];
        foreach ($pageRows as $idx => $row) {
            $ph = ':_cal_cnt_u_' . $idx;
            $inPh[] = $ph;
            $params[$ph] = (int) ($row['id'] ?? 0);
        }
        $safeAlias = SqlIdentifierValidator::quote($tableAlias);
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $calCols = array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $tableName));

        $where = "{$safeAlias}.`owner` IN (" . implode(', ', $inPh) . ')';
        if ($calCols === [] || in_array('special_access', $calCols, true)) {
            $where .= " AND {$safeAlias}.`special_access` = 1";
        }
        $start = $query->resolvedStart();
        $end = $query->resolvedEnd();
        if ($start !== null && $end !== null) {
            $where .= " AND ({$safeAlias}.`start_date` <= :_cal_cnt_end"
                . " AND {$safeAlias}.`end_date` >= :_cal_cnt_start)";
            $params[':_cal_cnt_start'] = $start;
            $params[':_cal_cnt_end'] = $end;
        }
        if ($filterWhere !== '') {
            $where .= " AND ({$filterWhere})";
        }

        $sql = "SELECT {$safeAlias}.`owner` AS `owner_id`, COUNT({$safeAlias}.`id`) AS `events_count` "
            . "FROM {$safeTable} {$safeAlias} WHERE {$where} GROUP BY {$safeAlias}.`owner`";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $counts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($row['owner_id'])) {
                $counts[(int) $row['owner_id']] = (int) ($row['events_count'] ?? 0);
            }
        }

        return $counts;
    }

    /**
     * @param list<array<string, mixed>> $pageRows
     * @param array<int, int>            $countsByUser
     * @return list<array<string, mixed>>
     */
    private function formatUserRows(array $pageRows, array $countsByUser, int $actorUserId): array
    {
        $users = [];
        foreach ($pageRows as $row) {
            $uid = (int) ($row['id'] ?? 0);
            $isCurrent = $uid === $actorUserId;
            $username = (string) ($row['username'] ?? '');
            $fullName = trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? '')));
            $cnName = trim((string) ($row['c_cn'] ?? ''));
            $displayName = $fullName;
            if ($displayName === '') {
                $displayName = $cnName !== '' ? $cnName : $username;
            }
            $status = strtolower((string) ($row['status'] ?? 'active'));
            $isActive = ($status === 'active' && (int) ($row['special_access'] ?? 1) === 1) ? 1 : 0;
            $count = $countsByUser[$uid] ?? (int) ($row['events_count'] ?? 0);

            $users[] = [
                'id'           => $uid,
                'username'     => $username,
                'full_name'    => $displayName,
                'label'        => $displayName . ($isCurrent ? ' (You)' : ''),
                'email'        => (string) ($row['email'] ?? ''),
                'color'        => (string) ($row['color'] ?? 'primary'),
                'is_active'    => $isActive,
                'optgroup'     => $isActive === 1 ? 'active' : 'inactive',
                'events_count' => $count,
                'is_current'   => $isCurrent,
            ];
        }

        return $users;
    }

    /** @param list<string> $userCols */
    private function buildBaseUserWhere(array $userCols): string
    {
        if ($userCols === []) {
            return "`u`.`status` = 'active' AND `u`.`special_access` = 1";
        }
        if (in_array('special_access', $userCols, true)) {
            return '`u`.`special_access` = 1';
        }

        return '1 = 1';
    }

    /**
     * @param list<string>         $userCols
     * @param array<string, mixed> $userParams
     */
    private function appendUserSearchWhere(
        PDO $pdo,
        string $search,
        array $userCols,
        string &$userWhere,
        array &$userParams,
    ): void {
        if ($search === '') {
            return;
        }
        $needle = SqlParameterSanitizer::likeContains(strtolower($search));
        $searchCols = ['username', 'email'];
        foreach (['first_name', 'last_name', 'c_cn'] as $col) {
            if (in_array($col, $userCols, true)) {
                $searchCols[] = $col;
            }
        }
        $orParts = [];
        $escape = SqlParameterSanitizer::likeEscapeClause($pdo);
        foreach ($searchCols as $idx => $col) {
            $ph = ':_cal_uq_' . $idx;
            $orParts[] = "LOWER(COALESCE(`u`.`{$col}`, '')) LIKE {$ph}{$escape}";
            $userParams[$ph] = $needle;
        }
        $userWhere .= ' AND (' . implode(' OR ', $orParts) . ')';
    }

    /** @param array<string, mixed> $params */
    private function appendHelpdeskUserCompanyWhere(
        PDO $pdo,
        string $prefix,
        string $moduleName,
        PermissionContext $context,
        PermissionGuard $guard,
        string &$userWhere,
        array &$params,
    ): bool {
        $userTable = "{$prefix}mod_users_records";
        $isCompanyScoped = TierAccessPolicy::hasCompanyIsolationForContext($context)
            || ($prefix !== '' && TierAccessPolicy::hasCompanyIsolationForPrefix($prefix));
        if (!$isCompanyScoped || $guard->canView($context, 'all_companies', $moduleName)) {
            return true;
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            return false;
        }
        if (SqlTableSchemaHelper::hasColumn($pdo, $userTable, 'company_id')) {
            $userWhere .= ' AND `u`.`company_id` = :_cal_u_cid';
            $params[':_cal_u_cid'] = $context->actorCompanyId;
        }

        return true;
    }

    /** @return array{event_types: list<array<string, string>>, statuses: list<array<string, string>>} */
    private function loadCalendarFacets(PDO $pdo): array
    {
        $panelPrefix = AppTier::panel()->prefix();
        if (SqlTableSchemaHelper::getTableColumns($pdo, AppTier::panel()->coreTable('picklist_value_records')) === []) {
            return self::defaultCalendarFacets();
        }
        $sql = 'SELECT `p`.`name` AS `picklist_name`, `v`.`value`, `v`.`label`, `v`.`color`, `v`.`icon_class` '
            . "FROM `{$panelPrefix}core_picklist_records` `p` "
            . "INNER JOIN `{$panelPrefix}core_picklist_value_records` `v` ON `v`.`picklist_id` = `p`.`id` "
            . "WHERE `p`.`name` IN ('calendar_event_type', 'calendar_status') AND `v`.`is_active` = 1 "
            . 'ORDER BY `v`.`sort_order` ASC, `v`.`id` ASC';
        $stmt = $pdo->query($sql);
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        if ($rows === []) {
            return self::defaultCalendarFacets();
        }
        $out = ['event_types' => [], 'statuses' => []];
        foreach ($rows as $r) {
            $entry = [
                'value' => (string) ($r['value'] ?? ''),
                'label' => (string) ($r['label'] ?? ''),
                'color' => (string) ($r['color'] ?? 'primary'),
                'icon'  => (string) ($r['icon_class'] ?? 'bi bi-circle'),
            ];
            if (($r['picklist_name'] ?? '') === 'calendar_event_type') {
                $out['event_types'][] = $entry;
            } else {
                $out['statuses'][] = $entry;
            }
        }

        return $out;
    }

    /** @return array{event_types: list<array<string, string>>, statuses: list<array<string, string>>} */
    private static function defaultCalendarFacets(): array
    {
        $map = static fn(string $v, string $l, string $c, string $i): array => [
            'value' => $v, 'label' => $l, 'color' => $c, 'icon' => 'bi bi-' . $i,
        ];

        return [
            'event_types' => [
                $map('meeting', 'Meeting', 'primary', 'people'),
                $map('call', 'Call', 'info', 'telephone'),
                $map('task', 'Task', 'warning', 'check2-square'),
                $map('presentation', 'Presentation', 'indigo', 'display'),
                $map('review', 'Review', 'success', 'clipboard-check'),
            ],
            'statuses' => [
                $map('planned', 'Planned', 'info', 'calendar-event'),
                $map('in_progress', 'In Progress', 'warning', 'play-circle'),
                $map('overdue', 'Overdue', 'danger', 'exclamation-circle'),
                $map('completed', 'Completed', 'success', 'check2-circle'),
                $map('cancelled', 'Cancelled', 'secondary', 'x-circle'),
                $map('postponed', 'Postponed', 'dark', 'arrow-repeat'),
            ],
        ];
    }
}
