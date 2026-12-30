<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Dto\EngineViewScopeDto;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Security\Support\CompanyIsolationKeyPolicy;
use App\Core\Engine\Application\Service\Kanban\KanbanCardEnricher;
use App\Core\Engine\Application\Service\Kanban\KanbanCardPayloadBuilder;
use App\Core\Engine\Application\Service\Kanban\KanbanModuleConfigResolver;
use App\Core\Engine\Application\Service\Kanban\KanbanScopeSqlBuilder;
use App\Core\Engine\Application\Service\Kanban\KanbanSummaryFieldResolver;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\EngineKanbanBoardRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineKanbanBoardRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use Exception;
use PDO;

/** Universal Kanban Board Query and Card Aggregation Service with fail-closed CBAC, BOLA, and field-level security. */
final readonly class KanbanBoardQueryService
{
    private const int MAX_CARD_LIMIT = 500;

    private PDO $pdo;
    private EngineKanbanBoardRepositoryInterface $repository;
    private KanbanModuleConfigResolver $configResolver;
    private KanbanSummaryFieldResolver $summaryFieldResolver;
    private KanbanCardEnricher $cardEnricher;
    private KanbanCardPayloadBuilder $payloadBuilder;
    private KanbanScopeSqlBuilder $scopeSqlBuilder;
    private string $tablePrefix;
    private ?PermissionGuard $guard;

    public function __construct(
        PDO|EngineKanbanBoardRepositoryInterface $pdo,
        ?KanbanModuleConfigResolver $configResolver = null,
        ?KanbanSummaryFieldResolver $summaryFieldResolver = null,
        ?KanbanCardEnricher $cardEnricher = null,
        ?string $tablePrefix = null,
        ?PermissionGuard $guard = null,
        ?SecurityFilterClauseBuilder $securityFilterBuilder = null,
    ) {
        $resolved = $tablePrefix !== null && TierRegistry::isValidPrefix(trim($tablePrefix))
            ? trim($tablePrefix)
            : trim((new TierPrefixResolver())->resolvePrefix());
        $this->tablePrefix = TierRegistry::isValidPrefix($resolved) ? $resolved : AppTier::panel()->prefix();
        $this->pdo = $pdo instanceof PDO ? $pdo : new PDO('sqlite::memory:');
        $this->repository = $pdo instanceof EngineKanbanBoardRepositoryInterface
            ? $pdo
            : new SqlEngineKanbanBoardRepository($this->pdo);
        $this->configResolver = $configResolver
            ?? new KanbanModuleConfigResolver($this->pdo, $this->tablePrefix, $this->repository);
        $this->summaryFieldResolver = $summaryFieldResolver
            ?? new KanbanSummaryFieldResolver($this->pdo, $this->tablePrefix, $this->repository);
        $this->cardEnricher = $cardEnricher
            ?? new KanbanCardEnricher($this->pdo, $this->tablePrefix, $this->repository);
        $this->payloadBuilder = new KanbanCardPayloadBuilder($this->pdo, $this->tablePrefix, $this->cardEnricher);
        $this->guard = $guard;
        $this->scopeSqlBuilder = new KanbanScopeSqlBuilder(
            $this->pdo,
            $this->tablePrefix,
            $securityFilterBuilder,
            $this->repository
        );
    }

    /** @return array<string, mixed>|null */
    public function fetchBoardData(
        string $module, ?PermissionContext $context = null,
        ?PermissionGuard $guard = null, ?EngineViewScopeDto $scope = null,
    ): ?array {
        $activeGuard = $guard ?? $this->guard;
        $config = $this->resolveAuthorizedBoardConfig($module, $context, $activeGuard, $scope);
        if ($config === null || $context === null || $activeGuard === null) {
            return null;
        }
        $columns = $config['picklist_id'] > 0 ? $this->fetchPicklistColumns((int) $config['picklist_id']) : [];
        $summaryFields = array_values(array_filter(
            $this->resolveSummaryFields($config),
            static fn(array $f): bool => $activeGuard->canField(
                $context, $module, (string) ($f['field_key'] ?? ''), 'read'
            )
        ));

        $prefix = TierRegistry::extractTablePrefix(strtolower((string) ((string) ($config['table'] ?? ''))))
            ?? $this->tablePrefix;
        $parentAuthorized = $scope === null
            || $this->scopeSqlBuilder->canAccessScopedParent($scope, $context, $activeGuard, $prefix);
        $records = $parentAuthorized
            ? $this->fetchModuleRecords($config, $summaryFields, $context, $activeGuard, $module, $scope)
            : [];

        return [
            'module'         => $module,
            'status_field'   => $config['status_col'],
            'summary_fields' => $summaryFields,
            'columns'        => $this->groupRecordsIntoColumns($columns, $records),
            'total_cards'    => count($records),
        ];
    }

    /** @return array<string, mixed>|null */
    private function resolveAuthorizedBoardConfig(
        string $module, ?PermissionContext $context, ?PermissionGuard $activeGuard, ?EngineViewScopeDto $scope,
    ): ?array {
        if (
            $context === null || !$context->isAuthenticated() || $activeGuard === null
            || !$this->isModuleAllowedForContext($module, $context)
            || !$activeGuard->canView($context, $module, $module)
        ) {
            return null;
        }
        $config = $this->resolveModuleConfig($module);
        if ($config === null || !$this->isTableInActorTier((string) ($config['table'] ?? ''), $context)) {
            return null;
        }
        $config = $this->applyGroupByOverride($config, $scope, $module, $context, $activeGuard);

        return $activeGuard->canField($context, $module, (string) $config['status_col'], 'read') ? $config : null;
    }

    /** @return array<string, mixed>|null */
    public function resolveModuleConfig(string $module): ?array
    {
        return $this->configResolver->resolveModuleConfig($module);
    }

    /** @param array<string, mixed> $config @return list<array<string, mixed>> */
    public function resolveSummaryFields(array $config): array
    {
        return $this->summaryFieldResolver->resolveSummaryFields($config);
    }

    /** @return list<array<string, mixed>> */
    public function fetchPicklistColumns(int $picklistId): array
    {
        return $this->repository->fetchActivePicklistColumns($this->tablePrefix, $picklistId);
    }

    /**
     * @param array<string, mixed>       $cfg
     * @param list<array<string, mixed>> $summaryFields
     * @return list<array<string, mixed>>
     */
    public function fetchModuleRecords(
        array $cfg, array $summaryFields, ?PermissionContext $context = null,
        ?PermissionGuard $guard = null, string $module = '', ?EngineViewScopeDto $scope = null,
    ): array {
        $activeGuard = $guard ?? $this->guard;
        $table = (string) ($cfg['table'] ?? '');
        $statusCol = (string) ($cfg['status_col'] ?? '');
        if (
            $context === null || !$context->isAuthenticated() || $activeGuard === null
            || !SqlIdentifierValidator::isValid($table) || !SqlIdentifierValidator::isValid($statusCol)
            || !$this->isTableInActorTier($table, $context)
        ) {
            return [];
        }
        $resolvedPrefix = TierRegistry::extractTablePrefix($table) ?? $this->tablePrefix;
        $modName = $module !== '' ? $module : $this->extractModuleNameFromTable($table, $resolvedPrefix);
        $moduleId = (int) ($cfg['mod_id'] ?? 0);
        $tableCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $colSelect = $this->buildBoardRecordSelectSql($table, $tableCols);
        $usersTable = AppTier::requireFromPrefix($resolvedPrefix)->usersTable();
        $rows = $this->fetchScopedModuleRecordRows(
            $table, $colSelect, $usersTable, $tableCols,
            ['modName' => $modName, 'moduleId' => $moduleId, 'context' => $context, 'guard' => $activeGuard], $scope
        );
        $prioPid = $this->cardEnricher->detectPriorityPicklistId($moduleId);
        $allPids = array_filter(array_map(static fn(array $f): int => (int) ($f['picklist_id'] ?? 0), $summaryFields));
        if ($prioPid > 0) {
            $allPids[] = $prioPid;
        }
        $closedStatuses = $this->payloadBuilder->resolveClosedStatuses((int) ($cfg['picklist_id'] ?? 0), $statusCol);
        $cardCtx = [
            'modName' => $modName, 'statusCol' => $statusCol, 'nameCol' => (string) ($cfg['name_col'] ?? ''),
            'codeField' => (string) ($cfg['code_field'] ?? ($cfg['kanban_config']['code_field'] ?? '')),
            'summaryFields' => $summaryFields, 'picklistMap' => $this->cardEnricher->loadPicklistValuesMap($allPids),
            'relationMap' => $this->cardEnricher->loadRelationLabelsMap($summaryFields, $rows, $context, $activeGuard),
            'priorityPicklist' => $prioPid, 'now' => date('Y-m-d H:i:s'),
            'closedStatuses' => $closedStatuses, 'context' => $context, 'guard' => $activeGuard,
        ];
        $result = [];
        foreach ($rows as $r) {
            if ($activeGuard->canRecord($context, $r + ['module_name' => $modName], 'read')) {
                $result[] = $this->payloadBuilder->buildCardPayload($r, $cardCtx);
            }
        }

        return $result;
    }

    /**
     * @param list<array<string, mixed>> $columns
     * @param list<array<string, mixed>> $records
     * @return list<array<string, mixed>>
     */
    public function groupRecordsIntoColumns(array $columns, array $records): array
    {
        return $this->payloadBuilder->groupRecordsIntoColumns($columns, $records);
    }

    /** @return array<string, mixed>|null */
    public function findRecord(
        string $table, int $id, ?PermissionContext $context = null, ?PermissionGuard $guard = null, string $module = '',
    ): ?array {
        $activeGuard = $guard ?? $this->guard;
        if (
            $context === null || !$context->isAuthenticated() || $activeGuard === null
            || !SqlIdentifierValidator::isValid($table) || $id <= 0 || !$this->isTableInActorTier($table, $context)
        ) {
            return null;
        }
        $prefix = TierRegistry::extractTablePrefix($table) ?? $this->tablePrefix;
        $modName = $module !== '' ? $module : $this->extractModuleNameFromTable($table, $prefix);

        return $this->queryAuthorizedRecordRow($table, $id, $modName, $context, $activeGuard);
    }

    private function extractModuleNameFromTable(string $table, string $prefix): string
    {
        $rest = str_starts_with($table, $prefix . 'mod_')
            ? substr($table, strlen($prefix) + 4)
            : $table;

        return (string) preg_replace('/_records$/', '', $rest);
    }

    /** @param array<string, mixed> $tableCols */
    private function buildBoardRecordSelectSql(string $table, array $tableCols): string
    {
        $colNames = $tableCols !== [] ? array_keys($tableCols) : ['id', 'special_access', 'owner'];
        $coExpr = (new CoOwnerSnapshotColumn())->expressionForTable($this->pdo, $table, '`r`');
        $parts = [];
        foreach ($colNames as $col) {
            if ($col === CoOwnerSnapshotColumn::COLUMN && $coExpr !== null) {
                continue;
            }
            $parts[] = '`r`.' . SqlIdentifierValidator::quote($col);
        }
        if ($coExpr !== null) {
            $parts[] = $coExpr;
        }

        return implode(', ', $parts);
    }

    /** @return array<string, mixed>|null */
    private function queryAuthorizedRecordRow(
        string $table, int $id, string $modName, PermissionContext $context, PermissionGuard $activeGuard,
    ): ?array {
        try {
            $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $table));
            $row = (new RecordSecurityRowReader())->fetch($this->pdo, $table, $id, $cols);
            if (
                $row === null
                || (in_array('special_access', $cols, true) && (int) ($row['special_access'] ?? 1) !== 1)
                || !$this->isFindRecordAllowedInCompanyScope($table, $cols, $row, $modName, $context, $activeGuard)
                || !$activeGuard->canRecord($context, $row + ['module_name' => $modName], 'read')
            ) {
                return null;
            }

            return $this->payloadBuilder->maskRecordFields($row, $modName, $context, $activeGuard);
        } catch (Exception $e) {
            error_log('Failed to fetch Kanban record: ' . $e->getMessage());

            return null;
        }
    }

    /** @param array<string, mixed> $config @return array<string, mixed> */
    private function applyGroupByOverride(
        array $config, ?EngineViewScopeDto $scope, string $module, PermissionContext $context, PermissionGuard $guard,
    ): array {
        $groupBy = $scope?->groupByField;
        $table = (string) ($config['table'] ?? '');
        if ($groupBy === null || $groupBy === '' || $groupBy === ($config['status_col'] ?? '')) {
            return $config;
        }
        $tableCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $prefix = TierRegistry::extractTablePrefix(strtolower((string) ($table))) ?? $this->tablePrefix;
        $kanbanCfg = is_array($config['kanban_config'] ?? null) ? $config['kanban_config'] : [];
        $modId = (int) ($config['mod_id'] ?? 0);
        $isAllowed = ($tableCols === [] || isset($tableCols[$groupBy]))
            && $guard->canField($context, $module, $groupBy, 'read')
            && $this->scopeSqlBuilder->isDeclaredGroupableField($prefix, $modId, $groupBy, $kanbanCfg);
        if (!$isAllowed) {
            return $config;
        }
        $config['status_col'] = $groupBy;
        $config['picklist_id'] = $this->scopeSqlBuilder->resolveFieldPicklistId($prefix, $modId, $groupBy);

        return $config;
    }

    /**
     * @param array<string, mixed> $tableCols
     * @param array<string, mixed> $boardScope
     * @return list<array<string, mixed>>
     */
    private function fetchScopedModuleRecordRows(
        string $table, string $colSelect, string $usersTable, array $tableCols,
        array $boardScope, ?EngineViewScopeDto $viewScope = null,
    ): array {
        [$whereSql, $params] = $this->scopeSqlBuilder->buildWhereClause($table, $tableCols, $boardScope, $viewScope);
        $limit = max(1, min(
            self::MAX_CARD_LIMIT,
            RuntimeSettingResolver::getInt('kanban_card_limit', $this->pdo, $this->tablePrefix, self::MAX_CARD_LIMIT)
        ));

        return $this->repository->fetchScopedBoardRecordRows(
            $table,
            $colSelect,
            $usersTable,
            $whereSql,
            $params,
            $limit
        );
    }

    private function isModuleAllowedForContext(string $module, PermissionContext $context): bool
    {
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($module, $context);
            return true;
        } catch (PermissionDeniedException) {
            return false;
        }
    }

    private function isTableInActorTier(string $table, PermissionContext $context): bool
    {
        $tier = AppTier::tryFromTierId($context->actorTierId);

        return ($tier !== null && $tier->isControlPlane())
            || ($tier !== null && str_starts_with($table, $tier->prefix()));
    }

    /** @param list<string> $cols @param array<string, mixed> $row */
    private function isFindRecordAllowedInCompanyScope(
        string $table, array $cols, array $row, string $module, PermissionContext $context, PermissionGuard $guard,
    ): bool {
        $isIsolated = TierAccessPolicy::hasCompanyIsolationForTable($table)
            || TierAccessPolicy::hasCompanyIsolationForContext($context);
        $tCol = $isIsolated ? CompanyIsolationKeyPolicy::tenantColumn(
            $module, in_array('company_id', $cols, true)
        ) : null;
        if ($tCol === null || $guard->canView($context, 'all_companies', $module)) {
            return true;
        }

        return $context->actorCompanyId !== null
            && $context->actorCompanyId > 0
            && (int) ($row[$tCol] ?? 0) === $context->actorCompanyId;
    }
}
