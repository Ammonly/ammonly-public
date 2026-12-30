<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Projects\Projects\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Access\Infrastructure\Repository\SqlAccessRepository;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;
use App\Modules\Workspace\Projects\Projects\Application\Repository\ProjectGanttRepositoryInterface;
use App\Modules\Workspace\Projects\Projects\Domain\Model\Project;
use App\Modules\Workspace\Projects\Projects\Domain\Model\ProjectStage;
use App\Modules\Workspace\Projects\Projects\Domain\Model\ProjectTask;
use PDO;

/** SQL Repository for querying Project, Stage, and Task data for Gantt chart generation with CBAC & BOLA. */
final readonly class SqlProjectGanttRepository implements ProjectGanttRepositoryInterface
{
    private const string MODULE_PROJECTS = 'projects';
    private const string MODULE_STAGES = 'project_stages';
    private const string MODULE_TASKS = 'project_tasks';

    private SecurityFilterClauseBuilder $securityFilterBuilder;
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        private ?PermissionGuard $permissionGuard = null,
        ?SecurityFilterClauseBuilder $securityFilterBuilder = null,
        ?string $tablePrefix = null,
    ) {
        $this->securityFilterBuilder = $securityFilterBuilder
            ?? new SecurityFilterClauseBuilder(null, null, $this->pdo);
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix(self::MODULE_PROJECTS);
    }

    public function getPdo(): PDO { return $this->pdo; }
    public function projectsTable(): string { return $this->tablePrefix . 'mod_projects_records'; }
    private function stagesTable(): string { return $this->tablePrefix . 'mod_project_stages_records'; }
    private function tasksTable(): string { return $this->tablePrefix . 'mod_project_tasks_records'; }

    /** @return array<string, mixed>|null */
    public function fetchProjectRow(int $id, ?PermissionContext $ctx = null, ?PermissionGuard $guard = null): ?array
    {
        $cols = '`r`.`id`, `r`.`project_name`, `r`.`project_status`, `r`.`start_date`, '
            . '`r`.`target_end_date`, `r`.`progress`, `r`.`color`';

        return $this->fetchSingleRow($this->projectsTable(), self::MODULE_PROJECTS, $cols, $id, $ctx, $guard);
    }

    /** @return array<string, mixed>|null */
    public function fetchStageRow(int $id, ?PermissionContext $ctx = null, ?PermissionGuard $guard = null): ?array
    {
        $cols = '`r`.`id`, `r`.`project_id`, `r`.`stage_name`, `r`.`start_date`, `r`.`end_date`, '
            . '`r`.`progress`, `r`.`stage_status`, `r`.`is_milestone`, `r`.`sort_order`';

        return $this->fetchSingleRow($this->stagesTable(), self::MODULE_STAGES, $cols, $id, $ctx, $guard);
    }

    /** @return list<array<string, mixed>> */
    public function fetchProjectStages(
        int $projectId, ?PermissionContext $context = null, ?PermissionGuard $guard = null
    ): array {
        return $this->fetchStagesByProjectIds([$projectId], $context, $guard)[$projectId] ?? [];
    }

    /**
     * @param list<int> $projectIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function fetchStagesByProjectIds(
        array $projectIds, ?PermissionContext $context = null, ?PermissionGuard $guard = null
    ): array {
        $activeGuard = $this->resolveGuard($guard);
        $cleanIds = array_values(array_unique(array_filter($projectIds, static fn(int $id): bool => $id > 0)));
        if ($cleanIds === [] || !$this->canAccessModule($activeGuard, $context, self::MODULE_STAGES)) {
            return [];
        }

        $table = $this->stagesTable();
        $params = [];
        $inClause = $this->buildNamedIdList($cleanIds, 'pid', $params);
        $scopeSql = $this->buildRecordScopeSql($table, self::MODULE_STAGES, $context, $activeGuard, $params);
        $extraCols = $this->resolveExtraOwnershipColumns($table);
        $quotedTable = SqlIdentifierValidator::quote($table);

        $stmt = $this->pdo->prepare(
            "SELECT `r`.`id`, `r`.`project_id`, `r`.`stage_name`, `r`.`start_date`, `r`.`end_date`, "
            . "`r`.`progress`, `r`.`stage_status`, `r`.`is_milestone`, `r`.`sort_order`{$extraCols} "
            . "FROM {$quotedTable} AS `r` "
            . "WHERE `r`.`project_id` IN ({$inClause}) AND `r`.`special_access` = 1{$scopeSql} "
            . 'ORDER BY `r`.`sort_order` ASC, `r`.`id` ASC'
        );
        $stmt->execute($params);

        return $this->groupAuthorizedRowsByProject(
            $stmt->fetchAll(PDO::FETCH_ASSOC), self::MODULE_STAGES, $context, $activeGuard
        );
    }

    /** @return list<array<string, mixed>> */
    public function fetchProjectTasks(
        int $projectId, ?PermissionContext $context = null, ?PermissionGuard $guard = null
    ): array {
        return $this->fetchTasksByProjectIds([$projectId], $context, $guard)[$projectId] ?? [];
    }

    /**
     * @param list<int> $projectIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function fetchTasksByProjectIds(
        array $projectIds, ?PermissionContext $context = null, ?PermissionGuard $guard = null
    ): array {
        $cleanIds = array_values(array_unique(array_filter($projectIds, static fn(int $id): bool => $id > 0)));
        $activeGuard = $this->resolveGuard($guard);
        if ($cleanIds === [] || !$this->canAccessModule($activeGuard, $context, self::MODULE_TASKS)) {
            return [];
        }

        $rows = $this->queryTaskRows('project_id', $cleanIds, $context, $activeGuard);

        return $this->groupAuthorizedRowsByProject($rows, self::MODULE_TASKS, $context, $activeGuard);
    }

    /** @return list<array<string, mixed>> */
    public function fetchStageTasks(
        int $stageId, ?PermissionContext $context = null, ?PermissionGuard $guard = null
    ): array {
        $activeGuard = $this->resolveGuard($guard);
        if ($stageId <= 0 || !$this->canAccessModule($activeGuard, $context, self::MODULE_TASKS)) {
            return [];
        }

        return array_values(array_filter(
            $this->queryTaskRows('stage_id', [$stageId], $context, $activeGuard),
            fn(array $row): bool => $this->isRowAuthorized($row, self::MODULE_TASKS, $context, $activeGuard)
        ));
    }

    /** @return list<array<string, mixed>> */
    public function fetchAllActiveProjects(
        int $limit = 50, ?PermissionContext $context = null, ?PermissionGuard $guard = null
    ): array {
        $activeGuard = $this->resolveGuard($guard);
        if (!$this->canAccessModule($activeGuard, $context, self::MODULE_PROJECTS)) {
            return [];
        }

        $table = $this->projectsTable();
        $safeLimit = max(1, min($limit, 200));
        $params = [];
        $scopeSql = $this->buildRecordScopeSql($table, self::MODULE_PROJECTS, $context, $activeGuard, $params);
        $extraCols = $this->resolveExtraOwnershipColumns($table);
        $quotedTable = SqlIdentifierValidator::quote($table);

        $stmt = $this->pdo->prepare(
            "SELECT `r`.`id`, `r`.`project_name`, `r`.`start_date`, `r`.`target_end_date`, "
            . "`r`.`progress`, `r`.`project_status`, `r`.`color`{$extraCols} "
            . "FROM {$quotedTable} AS `r` "
            . "WHERE `r`.`special_access` = 1{$scopeSql} "
            . "ORDER BY `r`.`start_date` ASC, `r`.`id` ASC LIMIT {$safeLimit}"
        );
        $stmt->execute($params);

        return array_values(array_filter(
            $stmt->fetchAll(PDO::FETCH_ASSOC),
            fn(array $row): bool => $this->isRowAuthorized($row, self::MODULE_PROJECTS, $context, $activeGuard)
        ));
    }

    /** @param array<string, mixed> $row */
    public function hydrateProject(array $row): Project
    {
        return ProjectGanttRowHydrator::hydrateProject($row);
    }

    /** @param array<string, mixed> $row */
    public function hydrateStage(array $row): ProjectStage
    {
        return ProjectGanttRowHydrator::hydrateStage($row);
    }

    /** @param array<string, mixed> $row */
    public function hydrateTask(array $row): ProjectTask
    {
        return ProjectGanttRowHydrator::hydrateTask($row);
    }

    /** @return array<string, mixed>|null */
    private function fetchSingleRow(
        string $table, string $module, string $baseSelect, int $id, ?PermissionContext $ctx, ?PermissionGuard $guard
    ): ?array {
        $activeGuard = $this->resolveGuard($guard);
        if (!$this->canAccessModule($activeGuard, $ctx, $module)) {
            return null;
        }
        $params = [':id' => $id];
        $scopeSql = $this->buildRecordScopeSql($table, $module, $ctx, $activeGuard, $params);
        $extraCols = $this->resolveExtraOwnershipColumns($table);
        $quotedTable = SqlIdentifierValidator::quote($table);

        $stmt = $this->pdo->prepare(
            "SELECT {$baseSelect}{$extraCols} FROM {$quotedTable} AS `r` "
            . "WHERE `r`.`id` = :id AND `r`.`special_access` = 1{$scopeSql} LIMIT 1"
        );
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return (is_array($row) && $this->isRowAuthorized($row, $module, $ctx, $activeGuard)) ? $row : null;
    }

    /**
     * @param list<int> $filterIds
     * @return list<array<string, mixed>>
     */
    private function queryTaskRows(
        string $filterColumn, array $filterIds, ?PermissionContext $context, PermissionGuard $activeGuard
    ): array {
        $table = $this->tasksTable();
        $col = $filterColumn === 'stage_id' ? 'stage_id' : 'project_id';
        $params = [];
        $inClause = $this->buildNamedIdList($filterIds, 'fid', $params);
        $scopeSql = $this->buildRecordScopeSql($table, self::MODULE_TASKS, $context, $activeGuard, $params);
        $tableCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $specialSql = ($tableCols === [] || isset($tableCols['special_access'])) ? ' AND `r`.`special_access` = 1' : '';
        $selectList = $this->buildTaskSelectList($tableCols);
        $orderSql = ($tableCols === [] || isset($tableCols['start_date']))
            ? '`r`.`start_date` ASC, `r`.`id` ASC' : '`r`.`id` ASC';
        $quotedTable = SqlIdentifierValidator::quote($table);

        $stmt = $this->pdo->prepare(
            "SELECT {$selectList} FROM {$quotedTable} AS `r` "
            . "WHERE `r`.`{$col}` IN ({$inClause}){$specialSql}{$scopeSql} ORDER BY {$orderSql}"
        );
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $tableCols */
    private function buildTaskSelectList(array $tableCols): string
    {
        $taskCols = [
            'id', 'project_id', 'stage_id', 'task_name', 'start_date', 'end_date',
            'progress', 'task_status', 'depends_on_task_id', 'priority', 'estimated_hours', 'actual_hours',
        ];
        $defaultWhenUnintrospected = [...$taskCols, 'owner', 'special_access'];
        $coOwners = (new CoOwnerSnapshotColumn())->expressionForTable($this->pdo, $this->tasksTable(), '`r`');
        $selected = [];
        foreach (array_values(array_unique([...$taskCols, ...RecordSecurityRowReader::SECURITY_COLUMNS])) as $col) {
            if ($col === CoOwnerSnapshotColumn::COLUMN && $coOwners !== null) {
                $selected[] = $coOwners;
            } elseif ($tableCols === [] ? in_array($col, $defaultWhenUnintrospected, true) : isset($tableCols[$col])) {
                $selected[] = "`r`.`{$col}`";
            }
        }

        return $selected !== [] ? implode(', ', $selected) : '`r`.`id`';
    }

    /**
     * @param list<int>            $ids
     * @param array<string, mixed> $params
     */
    private function buildNamedIdList(array $ids, string $prefix, array &$params): string
    {
        $placeholders = [];
        foreach ($ids as $idx => $id) {
            $ph = ':' . $prefix . '_' . $idx;
            $placeholders[] = $ph;
            $params[$ph] = $id;
        }

        return implode(', ', $placeholders);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, list<array<string, mixed>>>
     */
    private function groupAuthorizedRowsByProject(
        array $rows, string $module, ?PermissionContext $context, PermissionGuard $guard
    ): array {
        $grouped = [];
        foreach ($rows as $row) {
            if ($this->isRowAuthorized($row, $module, $context, $guard)) {
                $grouped[(int) ($row['project_id'] ?? 0)][] = $row;
            }
        }

        return $grouped;
    }

    private function canAccessModule(PermissionGuard $guard, ?PermissionContext $context, string $module): bool
    {
        return $context !== null && $context->isAuthenticated() && $guard->canView($context, $module, $module);
    }

    private function resolveExtraOwnershipColumns(string $table): string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $coOwners = (new CoOwnerSnapshotColumn())->expressionForTable($this->pdo, $table, '`r`');
        $extra = [];
        foreach (RecordSecurityRowReader::SECURITY_COLUMNS as $col) {
            if ($col === 'id') {
                continue;
            }
            if ($col === CoOwnerSnapshotColumn::COLUMN && $coOwners !== null) {
                $extra[] = $coOwners;
            } elseif (isset($cols[$col])) {
                $extra[] = "`r`.`{$col}`";
            }
        }

        return $extra !== [] ? ', ' . implode(', ', $extra) : '';
    }

    /** @param array<string, mixed> $params */
    private function buildRecordScopeSql(
        string $table, string $module, ?PermissionContext $context, PermissionGuard $guard, array &$params
    ): string {
        if ($context === null || !$context->isAuthenticated()) {
            return ' AND 1 = 0';
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $modMeta = isset($cols['owner'])
            ? new ModuleMetadata(1, 'crud', $module, $module, '/' . $module, '', '', '1.0', true, '', $table, 'r', 'id')
            : null;
        if ($modMeta === null || !$guard->shouldApplyOwnerScope($modMeta, $context)) {
            return '';
        }
        $useSubqueries = $this->canRunSecurityFilterSubqueries($table);
        if (!$useSubqueries) {
            $params[':gantt_owner_uid'] = $context->actorUserId;
        }

        return $useSubqueries
            ? ' AND ' . $this->securityFilterBuilder->buildOwnerCondition($modMeta, $context, $params)
            : ' AND `r`.`owner` = :gantt_owner_uid';
    }

    /** @param array<string, mixed> $row */
    private function isRowAuthorized(
        array $row, string $module, ?PermissionContext $context, PermissionGuard $guard
    ): bool {
        return $context !== null
            && $context->isAuthenticated()
            && $guard->canRecord($context, $row + ['module_name' => $module], 'read');
    }

    private function canRunSecurityFilterSubqueries(string $table): bool
    {
        if ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            return true;
        }
        $prefix = TierRegistry::extractTablePrefix(strtolower((string) ($table))) ?? $this->tablePrefix;

        return SqlTableSchemaHelper::getTableColumns($this->pdo, $prefix . 'core_access_user_owners') !== [];
    }

    private function resolveGuard(?PermissionGuard $guard): PermissionGuard
    {
        return $guard ?? $this->permissionGuard ?? new PermissionGuard(
            new SqlAccessRepository($this->pdo), new SqlProfilePermissionRepository($this->pdo)
        );
    }
}
