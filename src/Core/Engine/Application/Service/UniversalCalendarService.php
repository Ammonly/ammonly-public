<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Dto\CalendarEventsFilterDto;
use App\Core\Engine\Application\Dto\CalendarUsersQueryDto;
use App\Core\Engine\Application\Persistence\UniversalPersistenceManager;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\Calendar\CalendarAccessScopeGuard;
use App\Core\Engine\Application\Service\Calendar\CalendarFilterQueryService;
use App\Core\Engine\Application\Service\Calendar\CalendarUsersDirectoryService;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use Exception;
use PDO;

/** Handles calendar event listing, user scoping, related calendar records, and work time summaries. */
final readonly class UniversalCalendarService
{
    private CalendarEventFormatter $eventFormatter;
    private RelatedWorkTimeService $workTimeService;
    private CalendarAccessScopeGuard $scopeGuard;
    private CalendarUsersDirectoryService $usersDirectory;
    private CalendarFilterQueryService $filterQuery;

    public function __construct(
        private MetadataRepositoryInterface $metadata,
        private PermissionGuard $guard,
        private UniversalPersistenceManager $persistence,
        ?CalendarEventFormatter $eventFormatter = null,
        ?RelatedWorkTimeService $workTimeService = null,
    ) {
        $this->eventFormatter = $eventFormatter ?? new CalendarEventFormatter();
        $this->workTimeService = $workTimeService ?? new RelatedWorkTimeService();
        $this->scopeGuard = new CalendarAccessScopeGuard($this->metadata, $this->guard);
        $this->usersDirectory = new CalendarUsersDirectoryService();
        $this->filterQuery = new CalendarFilterQueryService(
            $this->scopeGuard,
            $this->workTimeService,
            $this->eventFormatter
        );
    }

    /** @return array<int, array<string, mixed>> */
    public function listCalendarEvents(
        string $moduleName,
        string $start,
        string $end,
        PermissionContext $context,
        ?int $filterId = null,
        ?string $userId = null,
        ?CalendarEventsFilterDto $advancedFilter = null,
    ): array {
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $module = $this->metadata->findModule($moduleName);
        $this->guard->assertReadAccess($module, $context);

        $tableName = $module->tableName;
        $tableAlias = $module->tableAlias !== '' ? $module->tableAlias : 'cal';
        $scopedModule = $module->withTableAlias($tableAlias);
        $applyOwner = $this->guard->shouldApplyOwnerScope($scopedModule, $context);
        $effectiveFilter = $advancedFilter ?? new CalendarEventsFilterDto(
            start: $start,
            end: $end,
            filterId: $filterId,
            userIds: $userId
        );
        if (
            $tableName === ''
            || !SqlIdentifierValidator::isValid($tableName)
            || !SqlIdentifierValidator::isValid($tableAlias)
            || ($applyOwner && $effectiveFilter->isExplicitEmptySelection())
        ) {
            return [];
        }
        $prefix = $this->scopeGuard->resolveTierPrefixForContext($context, $tableName, $module->name);
        $pdo = $this->persistence->getPdo();
        [$filterWhere, $filterParams] = $this->scopeGuard->buildMandatoryCalendarWhere(
            $pdo, $scopedModule, $context, $applyOwner, $effectiveFilter->resolvedFilterId() ?? $filterId
        );

        $params = array_merge($filterParams, [':start' => $start, ':end' => $end]);
        $safeAlias = SqlIdentifierValidator::quote($tableAlias);
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $tableName));
        $calCols = $this->scopeGuard->resolveCalendarColumnMap($module, $cols);
        $startColSql = SqlIdentifierValidator::quote($calCols['start_col']);
        $endColSql = SqlIdentifierValidator::quote($calCols['end_col']);
        $whereParts = [];
        if ($cols === [] || in_array('special_access', $cols, true)) {
            $whereParts[] = "({$safeAlias}.`special_access` = 1)";
        }
        $whereParts[] = "({$safeAlias}.{$endColSql} >= :start)";
        $whereParts[] = "({$safeAlias}.{$startColSql} <= :end)";
        $where = implode(' AND ', $whereParts);
        if ($filterWhere !== '') {
            $where .= " AND ({$filterWhere})";
        }
        $extraClause = $this->filterQuery->buildEventFilterClause(
            $pdo,
            $scopedModule,
            $prefix,
            $cols,
            $context,
            $applyOwner,
            $effectiveFilter
        );
        if ($extraClause === null) {
            return [];
        }
        if ($extraClause[0] !== '') {
            $where .= ' AND (' . $extraClause[0] . ')';
            $params = array_merge($params, $extraClause[1]);
        }

        $selectCols = $this->scopeGuard->buildCalendarSelectColumns(
            $safeAlias,
            $cols,
            $pdo,
            $scopedModule->tableName
        );
        $limit = max(1, min(5000, RuntimeSettingResolver::getInt('calendar_event_limit', $pdo, $prefix, 5000)));
        $sql = "SELECT {$selectCols} FROM {$safeTable} {$safeAlias} "
            . "WHERE {$where} ORDER BY {$safeAlias}.{$startColSql} ASC LIMIT {$limit}";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        /** @var list<array<string, mixed>> $records */
        $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $events = [];
        foreach ($records as $rec) {
            if ($this->guard->canRecord($context, $rec + ['module_name' => $module->name], 'read')) {
                $events[] = $this->eventFormatter->formatCalendarEvent(
                    $rec,
                    $this->guard,
                    $context,
                    $module->name,
                    $effectiveFilter->timezone
                );
            }
        }

        return $events;
    }

    /**
     * @return array{
     *     current_user_id: int,
     *     active_filter_id: int|null,
     *     active_filter_name: string,
     *     users: list<mixed>,
     *     pagination?: array{page: int, limit: int, has_more: bool},
     *     facets?: array<string, mixed>
     * }
     */
    public function listCalendarUsers(
        string $moduleName,
        PermissionContext $context,
        ?int $filterId = null,
        ?CalendarUsersQueryDto $query = null,
    ): array {
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $module = $this->metadata->findModule($moduleName);
        $this->guard->assertReadAccess($module, $context);

        $prefix = $this->scopeGuard->resolveTierPrefixForContext($context, $module->tableName, $module->name);
        $effectiveQuery = $query ?? new CalendarUsersQueryDto(filterId: $filterId);

        return $this->usersDirectory->listPaginatedUsers(
            $this->persistence->getPdo(),
            $module,
            $prefix,
            $context,
            $this->guard,
            $this->scopeGuard,
            $effectiveQuery
        );
    }

    /** @return list<array<string, mixed>> */
    public function listRelatedCalendarEvents(
        string $moduleName,
        int $id,
        ?PermissionContext $context = null
    ): array {
        if ($context === null || !$context->isAuthenticated()) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $pdo = $this->persistence->getPdo();
        $calModule = $this->scopeGuard->findOptionalModule('calendar');
        $prefix = $this->scopeGuard->resolveTierPrefixForContext($context, $calModule?->tableName, 'calendar');
        if (!$this->scopeGuard->verifyParentRecordReadAccess($pdo, $moduleName, $id, $context, $prefix)) {
            return [];
        }

        $calTable = ($calModule !== null && $calModule->tableName !== '')
            ? $calModule->tableName
            : "{$prefix}mod_calendar_records";
        $usersTable = "{$prefix}mod_users_records";
        [$whereClause, $params] = $this->workTimeService->buildRelatedParentWhere(
            $pdo, $prefix, 'calendar', 'cal', $moduleName, $id, $moduleName . ':' . $id
        );
        $whereClause .= ' AND `cal`.`special_access` = 1';

        if ($calModule !== null) {
            $this->guard->assertReadAccess($calModule, $context);
            if ($this->guard->shouldApplyOwnerScope($calModule, $context)) {
                $secBuilder = new SecurityFilterClauseBuilder(null, null, $pdo);
                $ownerCond = $secBuilder->buildOwnerCondition($calModule->withTableAlias('cal'), $context, $params);
                $whereClause .= ' AND (' . $ownerCond . ')';
            }
            $moduleAllowed = true;
        } else {
            $moduleAllowed = $this->guard->canView($context, 'module', 'calendar');
        }
        $companyOk = $moduleAllowed && $this->scopeGuard->appendHelpdeskCompanyClause(
            $pdo, $calTable, 'cal', 'calendar', $context, $whereClause, $params
        );
        if (!$companyOk) {
            return [];
        }

        $limit = max(1, min(5000, RuntimeSettingResolver::getInt('related_calendar_limit', $pdo, $prefix, 1000)));
        $safeCalTable = SqlIdentifierValidator::quote($calTable);
        $safeUsersTable = SqlIdentifierValidator::quote($usersTable);
        $sql = 'SELECT `cal`.`id`, `cal`.`subject`, `cal`.`start_date`, `cal`.`end_date`, '
            . '`cal`.`is_all_day`, `cal`.`status`, `cal`.`event_type`, `cal`.`priority`, '
            . '`cal`.`color`, `cal`.`location`, `cal`.`meeting_url`, `u`.`username` AS `owner_name` '
            . "FROM {$safeCalTable} `cal` LEFT JOIN {$safeUsersTable} `u` ON `u`.`id` = `cal`.`owner` "
            . "WHERE {$whereClause} ORDER BY `cal`.`start_date` DESC LIMIT {$limit}";

        return $this->fetchRowsSafely($pdo, $sql, $params, 'Failed to fetch related calendar events: ');
    }

    /**
     * @return array{
     *     summary: array{total_hours: float, total_minutes: int, billable_hours: float, count: int},
     *     items: list<array<string, mixed>>
     * }
     */
    public function listRelatedWorkTimeRecords(
        string $moduleName,
        int $id,
        ?PermissionContext $context = null
    ): array {
        if ($context === null || !$context->isAuthenticated()) {
            throw PermissionDeniedException::superuserRequired($moduleName);
        }
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $pdo = $this->persistence->getPdo();
        $wtModule = $this->scopeGuard->findOptionalModule('work_time');
        $prefix = $this->scopeGuard->resolveTierPrefixForContext($context, $wtModule?->tableName, 'work_time');
        $empty = [
            'summary' => ['total_hours' => 0.0, 'total_minutes' => 0, 'billable_hours' => 0.0, 'count' => 0],
            'items'   => [],
        ];
        if (!$this->scopeGuard->verifyParentRecordReadAccess($pdo, $moduleName, $id, $context, $prefix)) {
            return $empty;
        }

        $extraWhere = '';
        $extraParams = [];
        if ($wtModule !== null) {
            $this->guard->assertReadAccess($wtModule, $context);
            if ($this->guard->shouldApplyOwnerScope($wtModule, $context)) {
                $secBuilder = new SecurityFilterClauseBuilder(null, null, $pdo);
                $extraWhere = $secBuilder->buildOwnerCondition(
                    $wtModule->withTableAlias('wt'), $context, $extraParams
                );
            }
            $moduleAllowed = true;
        } else {
            $moduleAllowed = $this->guard->canView($context, 'module', 'work_time');
        }

        $wtTable = ($wtModule !== null && $wtModule->tableName !== '')
            ? $wtModule->tableName
            : "{$prefix}mod_work_time_records";
        $companyOk = $moduleAllowed && $this->scopeGuard->appendHelpdeskCompanyClause(
            $pdo, $wtTable, 'wt', 'work_time', $context, $extraWhere, $extraParams
        );
        if (!$companyOk) {
            return $empty;
        }

        return $this->workTimeService->listRelatedWorkTimeRecords(
            $pdo, $moduleName, $id, $extraWhere !== '' ? $extraWhere : null, $extraParams, $context, $prefix
        );
    }

    /** Marks source calendar event as postponed only after verifying `canRecord(..., 'edit')`. */
    public function markParentCalendarEventPostponed(
        int $parentId,
        ?PermissionContext $context = null,
        ?string $tableName = null
    ): void {
        if ($parentId <= 0) {
            return;
        }
        if ($context === null || !$context->isAuthenticated()) {
            throw PermissionDeniedException::superuserRequired('calendar');
        }

        $prefix = $this->scopeGuard->resolveTierPrefixForContext($context, $tableName, 'calendar');
        $table = ($tableName !== null && $tableName !== '') ? $tableName : "{$prefix}mod_calendar_records";
        SqlIdentifierValidator::assertIdentifier($table);
        $pdo = $this->persistence->getPdo();
        $safeTable = SqlIdentifierValidator::quote($table);
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $table));
        $saClause = ($cols === [] || in_array('special_access', $cols, true)) ? ' AND `special_access` = 1' : '';

        if ($cols !== []) {
            $colSql = implode(', ', array_map(SqlIdentifierValidator::quote(...), $cols));
            $fetchStmt = $pdo->prepare("SELECT {$colSql} FROM {$safeTable} WHERE `id` = :id{$saClause} LIMIT 1");
            $fetchStmt->execute([':id' => $parentId]);
            $parentRow = $fetchStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($parentRow)) {
                return;
            }
            if ((int) ($parentRow['is_locked'] ?? 0) === 1) {
                throw new PermissionDeniedException('Locked parent calendar event cannot be modified.');
            }
            $this->scopeGuard->assertHelpdeskRowCompanyScope($parentRow, 'calendar', $context, $prefix);
            if (!$this->guard->canRecord($context, $parentRow + ['module_name' => 'calendar'], 'edit')) {
                throw PermissionDeniedException::ownerRequired('calendar', (int) ($parentRow['owner'] ?? 0));
            }
        } elseif (!$this->guard->canRecord($context, ['owner' => 0, 'module_name' => 'calendar'], 'edit')) {
            throw PermissionDeniedException::superuserRequired('calendar');
        }

        $stmt = $pdo->prepare("UPDATE {$safeTable} SET `status` = :status WHERE `id` = :id{$saClause}");
        $stmt->execute([':status' => 'postponed', ':id' => $parentId]);
    }

    /** @param array<string, mixed> $params @return list<array<string, mixed>> */
    private function fetchRowsSafely(PDO $pdo, string $sql, array $params, string $logPrefix): array
    {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log($logPrefix . $e->getMessage());

            return [];
        }
    }
}
