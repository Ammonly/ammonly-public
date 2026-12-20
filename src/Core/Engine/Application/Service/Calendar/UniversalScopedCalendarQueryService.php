<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Calendar;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Dto\EngineViewScopeDto;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/** Universal date-range calendar projection service for ANY module possessing declared temporal columns. */
final readonly class UniversalScopedCalendarQueryService
{

    private string $defaultPrefix;
    private ?PermissionGuard $guard;
    private SecurityFilterClauseBuilder $securityFilterBuilder;

    public function __construct(
        private ?PDO $pdo,
        ?PermissionGuard $guard = null,
        ?string $defaultPrefix = null,
        ?SecurityFilterClauseBuilder $securityFilterBuilder = null,
    ) {
        $panelPrefix = AppTier::panel()->prefix();
        $this->guard = $guard;
        $resolved = $defaultPrefix !== null && TierRegistry::isValidPrefix((string) (trim($defaultPrefix)))
            ? trim($defaultPrefix)
            : trim((new TierPrefixResolver())->resolvePrefix());
        $this->defaultPrefix = TierRegistry::isValidPrefix((string) ($resolved)) ? $resolved : $panelPrefix;
        $this->securityFilterBuilder = $securityFilterBuilder ?? new SecurityFilterClauseBuilder(null, null, $pdo);
    }

    /** @return list<array<string, mixed>> */
    public function fetchScopedEvents(
        EngineViewScopeDto $scope,
        string $start,
        string $end,
        PermissionContext $context,
    ): array {
        $resolved = $this->resolveAuthorizedPrefixAndMeta($scope, $context);
        if ($resolved === null || $this->pdo === null || $this->guard === null) {
            return [];
        }
        [$activePrefix, $modMeta] = $resolved;
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $modMeta['table']);
        $projectionResolver = new ScopedCalendarProjectionResolver($this->pdo, $this->guard);
        [$startCol, $endCol, $titleCol] = $projectionResolver->resolve(
            $cols,
            $scope,
            $modMeta,
            $activePrefix,
            $context
        );
        if ($startCol === null) {
            return [];
        }

        return $this->queryProjectedEvents(
            $modMeta,
            $cols,
            ['start' => $startCol, 'end' => $endCol ?? $startCol, 'title' => $titleCol],
            $scope,
            $activePrefix,
            ['start' => $start, 'end' => $end, 'context' => $context]
        );
    }

    /** @return array{0: string, 1: array<string, mixed>}|null */
    private function resolveAuthorizedPrefixAndMeta(
        EngineViewScopeDto $scope,
        PermissionContext $context
    ): ?array {
        if ($this->pdo === null || $this->guard === null || !$context->isAuthenticated()) {
            return null;
        }
        $activePrefix = $this->resolveActiveTierPrefix($scope, $context);
        $allowed = $activePrefix !== null
            && $this->guard->canView($context, 'module', $scope->targetModule)
            && (!$scope->hasParentScope() || $this->canAccessParentRecord($scope, $context, $activePrefix));
        if (!$allowed) {
            return null;
        }
        $modMeta = $this->probePrefixModuleMetadata($this->pdo, $activePrefix, $scope->targetModule);

        return $modMeta !== null ? [$activePrefix, $modMeta] : null;
    }

    private function resolveActiveTierPrefix(EngineViewScopeDto $scope, PermissionContext $context): ?string
    {
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($scope->targetModule, $context);
            if ($scope->hasParentScope() && $scope->parentModule !== null) {
                CrossTierBoundaryGuard::assertModuleTierBoundary($scope->parentModule, $context);
            }
        } catch (PermissionDeniedException) {
            return null;
        }

        if ($context->actorTierId === AppTier::from('panel')->tierId()) {
            return $this->defaultPrefix;
        }

        return AppTier::tryFromTierId($context->actorTierId)?->prefix();
    }

    private function canAccessParentRecord(
        EngineViewScopeDto $scope,
        PermissionContext $context,
        string $activePrefix
    ): bool {
        if ($this->pdo === null || $this->guard === null) {
            return false;
        }
        $parentMod = (string) $scope->parentModule;
        $parentId = (int) $scope->parentRecordId;
        $parentMeta = $this->probePrefixModuleMetadata($this->pdo, $activePrefix, $parentMod);
        $parentTable = $parentMeta['table'] ?? ($activePrefix . 'mod_' . $parentMod . '_records');
        if (!str_starts_with($parentTable, $activePrefix)) {
            return false;
        }

        return $this->evaluateParentRecordAccess($parentTable, $parentMod, $parentId, $context, $activePrefix);
    }

    private function evaluateParentRecordAccess(
        string $parentTable,
        string $parentMod,
        int $parentId,
        PermissionContext $context,
        string $activePrefix
    ): bool {
        if ($this->pdo === null || $this->guard === null) {
            return false;
        }
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $parentTable) === []) {
            return $this->guard->canRecord(
                $context,
                ['id' => $parentId, 'owner' => -1, 'module_name' => $parentMod],
                'read'
            );
        }
        $parentRow = (new RecordSecurityRowReader())->fetch($this->pdo, $parentTable, $parentId);
        $validRow = $parentRow !== null
            && ((int) ($parentRow['special_access'] ?? 1) === 1)
            && $this->isHelpdeskParentCompanyAllowed($parentRow, $parentMod, $context, $activePrefix);

        return $validRow && $this->guard->canRecord($context, $parentRow + ['module_name' => $parentMod], 'read');
    }

    /** @param array<string, mixed> $parentRow */
    private function isHelpdeskParentCompanyAllowed(
        array $parentRow,
        string $parentMod,
        PermissionContext $context,
        string $activePrefix
    ): bool {
        $isCompanyScoped = TierAccessPolicy::hasCompanyIsolationForContext($context)
            || ($activePrefix !== '' && TierAccessPolicy::hasCompanyIsolationForPrefix($activePrefix));
        if (
            $this->guard === null
            || !$isCompanyScoped
            || $this->guard->canView($context, 'all_companies', $parentMod)
            || !array_key_exists('company_id', $parentRow)
        ) {
            return true;
        }

        return $context->actorCompanyId !== null
            && $context->actorCompanyId > 0
            && (int) $parentRow['company_id'] === $context->actorCompanyId;
    }

    /** @return array<string, mixed>|null */
    private function probePrefixModuleMetadata(PDO $pdo, string $prefix, string $moduleName): ?array
    {
        $modTable = $prefix . 'core_module_records';
        $modCols = SqlTableSchemaHelper::getTableColumns($pdo, $modTable);
        if ($modCols === []) {
            return null;
        }
        $selectCols = ['`table_name`', '`route_url`'];
        foreach (['id', 'calendar_config_json'] as $optCol) {
            if (isset($modCols[$optCol])) {
                $selectCols[] = "`{$optCol}`";
            }
        }
        try {
            $stmt = $pdo->prepare(
                'SELECT ' . implode(', ', $selectCols) . ' FROM ' . SqlIdentifierValidator::quote($modTable)
                . ' WHERE `name` = :mod AND `is_active` = 1 LIMIT 1'
            );
            $stmt->execute([':mod' => $moduleName]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $tblName = is_array($row) ? (string) ($row['table_name'] ?? '') : '';
            if (
                is_array($row)
                && $tblName !== ''
                && SqlIdentifierValidator::isValid($tblName)
                && str_starts_with($tblName, $prefix)
            ) {
                $modId = isset($row['id']) ? (int) $row['id'] : 0;

                return [
                    'id'              => $modId,
                    'table'           => $tblName,
                    'route'           => (string) ($row['route_url'] ?? ('/' . str_replace('_', '-', $moduleName))),
                    'calendar_config' => $this->decodeCalendarConfig($row['calendar_config_json'] ?? null),
                    'title_field'     => $modId > 0
                        ? SqlModuleCatalogReader::queryPrimaryTitleField($pdo, $prefix . 'core_field_records', $modId)
                        : null,
                ];
            }
        } catch (PDOException $e) {
            error_log('[UniversalScopedCalendarQueryService::probePrefixModuleMetadata] ' . $e->getMessage());
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function decodeCalendarConfig(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array{id: int, table: string, route: string}            $modMeta
     * @param array<string, mixed>                                    $cols
     * @param array{start: string, end: string, title: string|null}   $projection
     * @param array<string, mixed>                                    $window
     * @return list<array<string, mixed>>
     */
    private function queryProjectedEvents(
        array $modMeta,
        array $cols,
        array $projection,
        EngineViewScopeDto $scope,
        string $activePrefix,
        array $window,
    ): array {
        if ($this->pdo === null || $this->guard === null) {
            return [];
        }
        $startCol = $projection['start'];
        $endCol = $projection['end'];
        $titleCol = $projection['title'];
        $table = $modMeta['table'];
        /** @var PermissionContext $ctx */
        $ctx = $window['context'];
        $where = isset($cols['special_access']) ? ['`r`.`special_access` = 1'] : [];
        $where[] = '`r`.' . SqlIdentifierValidator::quote($endCol) . ' >= :w_start';
        $where[] = '`r`.' . SqlIdentifierValidator::quote($startCol) . ' <= :w_end';
        $params = [':w_start' => (string) $window['start'], ':w_end' => (string) $window['end']];

        $filterBuilder = new ScopedCalendarRelationFilterBuilder(
            $this->pdo,
            $activePrefix,
            $this->guard,
            $this->securityFilterBuilder
        );
        if ($scope->hasParentScope()) {
            $filterBuilder->appendParentScopeFilter($modMeta, $cols, $scope, $where, $params);
        }
        $filterBuilder->appendVisibilityScopeFilter($modMeta, $cols, $scope->targetModule, $ctx, $where, $params);

        $wanted = array_values(array_unique(array_filter([
            'id', $startCol, $endCol, $titleCol, ...RecordSecurityRowReader::SECURITY_COLUMNS,
        ])));
        $coExpr = (new CoOwnerSnapshotColumn())->expressionForTable($this->pdo, $table, '`r`');
        $selectExprs = [];
        foreach ($wanted as $c) {
            if ($c === CoOwnerSnapshotColumn::COLUMN && $coExpr !== null) {
                $selectExprs[] = $coExpr;
            } elseif (isset($cols[$c])) {
                $selectExprs[] = '`r`.' . SqlIdentifierValidator::quote($c);
            }
        }
        $colSql = implode(', ', $selectExprs);
        $limit = max(
            1,
            min(5000, RuntimeSettingResolver::getInt('scoped_calendar_event_limit', $this->pdo, $activePrefix, 1000))
        );
        $sql = "SELECT {$colSql} FROM " . SqlIdentifierValidator::quote($table) . ' AS `r`'
            . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY `r`.' . SqlIdentifierValidator::quote($startCol) . " ASC LIMIT {$limit}";

        return $this->mapAuthorizedEvents(
            $this->executeProjectionSelect($sql, $params),
            $modMeta,
            $startCol,
            $endCol,
            $titleCol,
            $scope->targetModule,
            $ctx
        );
    }

    /** @param array<string, mixed> $params @return list<array<string, mixed>> */
    private function executeProjectionSelect(string $sql, array $params): array
    {
        try {
            $stmt = $this->pdo?->prepare($sql);
            $stmt?->execute($params);

            return $stmt !== null ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (PDOException $e) {
            error_log('[UniversalScopedCalendarQueryService::queryProjectedEvents] ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @param list<array<string, mixed>>                   $rows
     * @param array{id: int, table: string, route: string} $modMeta
     * @return list<array<string, mixed>>
     */
    private function mapAuthorizedEvents(
        array $rows,
        array $modMeta,
        string $startCol,
        string $endCol,
        ?string $titleCol,
        string $targetMod,
        PermissionContext $ctx,
    ): array {
        if ($this->guard === null) {
            return [];
        }
        $canTitle = $titleCol !== null && $this->guard->canField($ctx, $targetMod, $titleCol, 'read');
        $events = [];
        foreach ($rows as $r) {
            if (!$this->guard->canRecord($ctx, $r + ['module_name' => $targetMod], 'read')) {
                continue;
            }
            $id = (int) ($r['id'] ?? 0);
            $events[] = [
                'id'     => $id,
                'module' => $targetMod,
                'title'  => ($canTitle && !empty($r[$titleCol])) ? (string) $r[$titleCol] : ('#' . $id),
                'start'  => (string) ($r[$startCol] ?? ''),
                'end'    => (string) ($r[$endCol] ?? $r[$startCol] ?? ''),
                'url'    => rtrim($modMeta['route'], '/') . '/' . $id,
            ];
        }

        return $events;
    }
}
