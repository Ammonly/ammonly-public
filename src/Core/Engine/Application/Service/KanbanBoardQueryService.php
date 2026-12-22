<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Dto\EngineViewScopeDto;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\{CrossTierBoundaryGuard, PermissionGuard};
use App\Core\Engine\Application\Service\Kanban\{
    KanbanCardEnricher, KanbanCardPayloadBuilder, KanbanModuleConfigResolver,
    KanbanScopeSqlBuilder, KanbanSummaryFieldResolver
};
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\{Application\Service\TierPrefixResolver, Domain\Model\AppTier, Domain\Service\TierRegistry};
use Exception;
use PDO;
use PDOException;

/** Universal Kanban Board Query and Card Aggregation Service with fail-closed CBAC, BOLA, and field-level security. */
final readonly class KanbanBoardQueryService
{
    private const int MAX_CARD_LIMIT = 500;

    private KanbanModuleConfigResolver $configResolver;
    private KanbanSummaryFieldResolver $summaryFieldResolver;
    private KanbanCardEnricher $cardEnricher;
    private KanbanCardPayloadBuilder $payloadBuilder;
    private KanbanScopeSqlBuilder $scopeSqlBuilder;
    private string $tablePrefix;
    private ?PermissionGuard $guard;

    public function __construct(
        private PDO $pdo,
        ?KanbanModuleConfigResolver $configResolver = null,
        ?KanbanSummaryFieldResolver $summaryFieldResolver = null,
        ?KanbanCardEnricher $cardEnricher = null,
        ?string $tablePrefix = null,
        ?PermissionGuard $guard = null,
        ?SecurityFilterClauseBuilder $securityFilterBuilder = null,
    ) {
        $resolved = $tablePrefix !== null && TierRegistry::isValidPrefix((string) (trim($tablePrefix)))
            ? trim($tablePrefix)
            : trim((new TierPrefixResolver())->resolvePrefix());
        $this->tablePrefix = TierRegistry::isValidPrefix((string) $resolved) ? $resolved : AppTier::panel()->prefix();
        $this->configResolver = $configResolver ?? new KanbanModuleConfigResolver($this->pdo, $this->tablePrefix);
        $this->summaryFieldResolver = $summaryFieldResolver
            ?? new KanbanSummaryFieldResolver($this->pdo, $this->tablePrefix);
        $this->cardEnricher = $cardEnricher ?? new KanbanCardEnricher($this->pdo, $this->tablePrefix);
        $this->payloadBuilder = new KanbanCardPayloadBuilder($this->pdo, $this->tablePrefix, $this->cardEnricher);
        $this->guard = $guard;
        $this->scopeSqlBuilder = new KanbanScopeSqlBuilder($pdo, $this->tablePrefix, $securityFilterBuilder);
    }

    /** @return array<string, mixed>|null */
    public function fetchBoardData(
        string $module,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
        ?EngineViewScopeDto $scope = null,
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
        string $module,
        ?PermissionContext $context,
        ?PermissionGuard $activeGuard,
        ?EngineViewScopeDto $scope,
    ): ?array {
        if (
            $context === null
            || !$context->isAuthenticated()
            || $activeGuard === null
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
        foreach (array_unique([$this->tablePrefix, AppTier::panel()->prefix()]) as $pfx) {
            $table = $pfx . 'core_picklist_value_records';
            if (!SqlIdentifierValidator::isValid($table)) {
                continue;
            }
            try {
                $safeTable = SqlIdentifierValidator::quote($table);
                $sql = "SELECT `value` AS `value_key`, `label`, COALESCE(`color`, 'secondary') AS `badge_color`, "
                    . "`icon_class` FROM {$safeTable} WHERE `picklist_id` = :pid AND `is_active` = 1 "
                    . 'ORDER BY `sort_order` ASC, `id` ASC';
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute([':pid' => $picklistId]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                if ($rows !== []) {
                    return $rows;
                }
            } catch (PDOException $e) {
                error_log('KanbanBoardQueryService picklist fetch error: ' . $e->getMessage());
            }
        }

        return [];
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
        $modName = $module !== ''
            ? $module
            : (string) preg_replace(['/^[a-z][a-z0-9]{0,6}_mod_/', '/_records$/'], '', $table);
        $moduleId = (int) ($cfg['mod_id'] ?? 0);
        $tableCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $colNames = $tableCols !== [] ? array_keys($tableCols) : ['id', 'special_access', 'owner'];
        $colSelect = implode(
            ', ',
            array_map(static fn(string $c): string => '`r`.' . SqlIdentifierValidator::quote($c), $colNames)
        );
        $resolvedPrefix = TierRegistry::extractTablePrefix($table) ?? $this->tablePrefix;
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
        $modName = $module !== ''
            ? $module
            : (string) preg_replace(['/^[a-z][a-z0-9]{0,6}_mod_/', '/_records$/'], '', $table);

        return $this->queryAuthorizedRecordRow($table, $id, $modName, $context, $activeGuard);
    }

    /** @return array<string, mixed>|null */
    private function queryAuthorizedRecordRow(
        string $table,
        int $id,
        string $modName,
        PermissionContext $context,
        PermissionGuard $activeGuard,
    ): ?array {
        try {
            $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $table));
            $where = in_array('special_access', $cols, true) ? ['`id` = :id', '`special_access` = 1'] : ['`id` = :id'];
            $params = [':id' => $id];
            $companyOk = $this->appendFindRecordCompanyScope(
                $table, $cols, $modName, $context, $activeGuard, $where, $params
            );
            if (!$companyOk) {
                return null;
            }
            $colList = $cols !== [] ? implode(', ', array_map(SqlIdentifierValidator::quote(...), $cols)) : '`id`';
            $sql = 'SELECT ' . $colList . ' FROM ' . SqlIdentifierValidator::quote($table)
                . ' WHERE ' . implode(' AND ', $where) . ' LIMIT 1';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return (is_array($row) && $activeGuard->canRecord($context, $row + ['module_name' => $modName], 'read'))
                ? $this->payloadBuilder->maskRecordFields($row, $modName, $context, $activeGuard)
                : null;
        } catch (Exception $e) {
            error_log('Failed to fetch Kanban record: ' . $e->getMessage());

            return null;
        }
    }

    /** @param array<string, mixed> $config @return array<string, mixed> */
    private function applyGroupByOverride(
        array $config,
        ?EngineViewScopeDto $scope,
        string $module,
        PermissionContext $context,
        PermissionGuard $guard,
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
        $safeTable = SqlIdentifierValidator::quote($table);
        $safeUsers = SqlIdentifierValidator::quote($usersTable);
        $limit = max(1, min(
            self::MAX_CARD_LIMIT,
            RuntimeSettingResolver::getInt('kanban_card_limit', $this->pdo, $this->tablePrefix, self::MAX_CARD_LIMIT)
        ));
        $sql = "SELECT {$colSelect}, COALESCE(`u`.`c_cn`, `u`.`username`, 'None') AS `owner_name`, "
            . "COALESCE(`u`.`avatar_url`, '') AS `owner_avatar` FROM {$safeTable} AS `r` "
            . "LEFT JOIN {$safeUsers} AS `u` ON `u`.`id` = `r`.`owner` "
            . "WHERE {$whereSql} ORDER BY `r`.`id` DESC LIMIT {$limit}";
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            $fallback = "SELECT {$colSelect} FROM {$safeTable} AS `r` "
                . "WHERE {$whereSql} ORDER BY `r`.`id` DESC LIMIT {$limit}";
            $stmt = $this->pdo->prepare($fallback);
            $stmt->execute($params);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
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

        return $context->actorTierId === AppTier::from('panel')->tierId()
            || ($tier !== null && str_starts_with($table, $tier->prefix()));
    }

    /** @param list<string> $cols @param list<string> $where @param array<string, mixed> $params */
    private function appendFindRecordCompanyScope(
        string $table, array $cols, string $module, PermissionContext $context, PermissionGuard $guard,
        array &$where, array &$params,
    ): bool {
        $hdTier = AppTier::helpdesk();
        $isHd = str_starts_with($table, $hdTier->prefix()) || $context->actorTierId === $hdTier->tierId();
        $tCol = $isHd ? \App\Core\Engine\Application\Security\Support\HelpdeskTenantKeyPolicy::tenantColumn(
            $module, in_array('company_id', $cols, true)
        ) : null;
        if ($tCol === null || $guard->canView($context, 'all_companies', $module)) {
            return true;
        }
        if ($context->actorCompanyId !== null && $context->actorCompanyId > 0) {
            $where[] = SqlIdentifierValidator::quote($tCol) . ' = :cid';
            $params[':cid'] = $context->actorCompanyId;
            return true;
        }

        return false;
    }
}
