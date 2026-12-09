<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\Support\PermissionContextIdentityHydrator;
use App\Core\Api\Application\Service\EngineModuleTierGuard;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlMetadataRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Grid\Widget\Domain\Model\GridTabDto;
use App\Core\Grid\Widget\Domain\Model\WidgetTierScope;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * Queries module-isolated Grid and Dashboard tabs (`Primary` + user/shared `{prefix}core_grid_tab_records`).
 *
 * Guarantees zero cross-module tab leaking onto `/dashboard` or module `/grid` views while allowing
 * users to organize widgets into multiple named tabs per module/tier.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class GridTabsQueryService implements GridTabsQueryServiceInterface
{
    private string $tablePrefix;

    public function __construct(
        private MetadataRepositoryInterface $metadataRepository,
        private PDO $pdo,
        ?string $tablePrefix = null,
        private ?PermissionGuard $guard = null,
        private ?string $tierQuerySlug = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if ($resolvedPrefix !== '') {
            SqlIdentifierValidator::assertIdentifier($resolvedPrefix);
        }
        $this->tablePrefix = $resolvedPrefix;
    }

    /** Returns a clone scoped to the validated tier's physical metadata tables and query parameter. */
    public function forScope(WidgetTierScope $scope): self
    {
        $repo = $scope->isCrossTier
            ? new SqlMetadataRepository($this->pdo, null, null, null, $scope->tablePrefix)
            : $this->metadataRepository;

        return new self($repo, $this->pdo, $scope->tablePrefix, $this->guard, $scope->tierQueryValue());
    }

    /** {@inheritDoc} */
    public function getGridTabs(
        string $activeModuleName,
        PermissionContext $context,
        string $contextView = 'grid',
        ?int $activeTabId = null,
    ): array {
        if ($this->guard === null || !$context->isAuthenticated()) {
            return [];
        }
        $effectiveView = $activeModuleName === 'dashboard' ? 'dashboard' : $contextView;
        [$targetModuleName, $resolvedTabId] = $this->resolveTargetModuleAndTabId(
            $activeModuleName,
            $effectiveView,
            $activeTabId
        );
        [$allowed, $targetModule] = $this->resolveAuthorizedModule($targetModuleName, $context);
        if (!$allowed) {
            return [];
        }

        return $this->assembleTabs($targetModuleName, $targetModule, $effectiveView, $resolvedTabId, $context);
    }

    /** @return array{0: bool, 1: ModuleMetadata|null} */
    private function resolveAuthorizedModule(string $targetModuleName, PermissionContext $context): array
    {
        if ($targetModuleName === '' || $this->guard === null) {
            return [false, null];
        }
        $activeTier = AppTier::tryFromPrefix($this->tablePrefix) ?? AppTier::from('panel');
        $tierAllowed = $targetModuleName === 'dashboard'
            || (new EngineModuleTierGuard($this->pdo))->isModuleAllowedForTier($activeTier, $targetModuleName);
        if (!$tierAllowed || !$this->guard->canView($context, $targetModuleName, $targetModuleName)) {
            return [false, null];
        }
        $targetModule = $this->findModuleSafely($targetModuleName);

        return [$targetModule !== null || $targetModuleName === 'dashboard', $targetModule];
    }

    /** @return list<GridTabDto> */
    private function assembleTabs(
        string $targetModuleName,
        ?ModuleMetadata $targetModule,
        string $contextView,
        ?int $resolvedTabId,
        PermissionContext $context,
    ): array {
        $moduleId = $targetModule !== null ? $targetModule->id : 0;
        $customRows = $moduleId > 0 ? $this->fetchAccessibleCustomTabs($moduleId, $context) : [];
        $activeTabId = ($resolvedTabId !== null && $this->containsTabId($customRows, $resolvedTabId))
            ? $resolvedTabId
            : null;

        $tabs = [
            $this->buildPrimaryTab($targetModuleName, $targetModule, $contextView, $activeTabId === null, $context),
        ];
        $canManageSystem = $this->guard !== null
            && $this->guard->canAction($context, 'manage_system_filters', 'engine');

        foreach ($customRows as $row) {
            $tid = (int) $row['id'];
            $count = (int) ($row['widget_count'] ?? 0);
            $ownerId = (int) ($row['owner'] ?? 0);
            $icon = trim((string) ($row['icon_class'] ?? ''));
            $tabs[] = new GridTabDto(
                moduleName: 'tab_' . $tid,
                label: (string) $row['label'],
                iconClass: $icon !== '' ? $icon : 'bi bi-grid-1x2',
                url: $this->resolveCustomTabUrl($targetModuleName, $targetModule, $contextView, $tid),
                isActive: $activeTabId === $tid,
                hasWidgets: $count > 0,
                widgetCount: $count,
                tabId: $tid,
                isCustom: ($ownerId > 0 && $ownerId === $context->actorUserId) || $canManageSystem
            );
        }

        return $tabs;
    }

    /** @return array{0: string, 1: int|null} */
    private function resolveTargetModuleAndTabId(
        string $activeModuleName,
        string $contextView,
        ?int $explicitTabId,
    ): array {
        $resolvedTabId = ($explicitTabId !== null && $explicitTabId > 0) ? $explicitTabId : null;
        if ($contextView === 'dashboard') {
            if ($resolvedTabId === null && preg_match('/^tab_(\d+)$/', $activeModuleName, $m) === 1) {
                $resolvedTabId = (int) $m[1];
            }

            return ['dashboard', $resolvedTabId];
        }

        if (str_contains($activeModuleName, ':tab_')) {
            [$modPart, $tabPart] = explode(':tab_', $activeModuleName, 2);
            if ($resolvedTabId === null && ctype_digit($tabPart) && (int) $tabPart > 0) {
                $resolvedTabId = (int) $tabPart;
            }

            return [trim($modPart), $resolvedTabId];
        }

        return [trim($activeModuleName), $resolvedTabId];
    }

    private function buildPrimaryTab(
        string $moduleName,
        ?ModuleMetadata $module,
        string $contextView,
        bool $isActive,
        PermissionContext $context,
    ): GridTabDto {
        $moduleId = $module !== null ? $module->id : 0;
        $count = $this->countPrimaryActiveWidgets($moduleId, $context->actorUserId);
        $defaultIcon = $contextView === 'dashboard' ? 'bi bi-speedometer2' : 'bi bi-grid-1x2';
        $icon = ($module !== null && $module->iconClass !== '') ? $module->iconClass : $defaultIcon;

        if ($contextView === 'dashboard') {
            return new GridTabDto(
                moduleName: 'dashboard',
                label: 'Primary',
                iconClass: $icon,
                url: $this->appendTierQuery('/dashboard'),
                isActive: $isActive,
                hasWidgets: $count > 0,
                widgetCount: $count,
                tabId: null,
                isCustom: false
            );
        }

        return new GridTabDto(
            moduleName: $moduleName,
            label: 'Primary',
            iconClass: $icon,
            url: $this->resolveModuleGridUrl($moduleName, $module !== null ? $module->routeUrl : ''),
            isActive: $isActive,
            hasWidgets: $count > 0,
            widgetCount: $count,
            tabId: null,
            isCustom: false
        );
    }

    private function resolveCustomTabUrl(
        string $moduleName,
        ?ModuleMetadata $module,
        string $contextView,
        int $tabId,
    ): string {
        if ($contextView === 'dashboard') {
            return $this->appendTierQuery('/dashboard?tab=tab_' . $tabId);
        }

        $baseUrl = $this->resolveModuleGridUrl($moduleName, $module !== null ? $module->routeUrl : '');
        $sep = str_contains($baseUrl, '?') ? '&' : '?';

        return $baseUrl . $sep . 'tab_id=' . $tabId;
    }

    private function resolveModuleGridUrl(string $moduleName, string $routeUrl): string
    {
        $baseRoute = rtrim($routeUrl, '/');

        return $this->appendTierQuery(($baseRoute !== '' ? $baseRoute : '/' . $moduleName) . '/grid');
    }

    private function appendTierQuery(string $url): string
    {
        if ($this->tierQuerySlug === null || $this->tierQuerySlug === '') {
            return $url;
        }
        $sep = str_contains($url, '?') ? '&' : '?';

        return $url . $sep . 'tier=' . rawurlencode($this->tierQuerySlug);
    }

    /** @return list<array<string, mixed>> */
    private function fetchAccessibleCustomTabs(int $moduleId, PermissionContext $context): array
    {
        $tabsTable = $this->tablePrefix . 'core_grid_tab_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $tabsTable, 'module_id')) {
            return [];
        }

        try {
            $relTable = $this->tablePrefix . 'core_relation_grid_records';
            $hasRelTabId = SqlTableSchemaHelper::hasColumn($this->pdo, $relTable, 'tab_id');
            $visSql = $hasRelTabId ? $this->buildVisiblePlacementSqlClause($relTable, 'rg', ':uid_vis') : '';
            $qtTabs = SqlIdentifierValidator::quote($tabsTable);
            $qtRel = SqlIdentifierValidator::quote($relTable);
            $coSelect = ', ' . (new CoOwnerSnapshotColumn())->selectOrNull($this->pdo, $tabsTable, '`t`');
            $countExpr = $hasRelTabId
                ? "(SELECT COUNT(*) FROM {$qtRel} rg
                    WHERE rg.`tab_id` = t.`id` AND rg.`module_id` = t.`module_id` AND rg.`is_active` = 1{$visSql})"
                : '0';
            $sql = "SELECT t.`id`, t.`name`, t.`label`, t.`icon_class`, t.`owner`, t.`is_shared`, t.`is_default`"
                . "{$coSelect}, {$countExpr} AS `widget_count`
                   FROM {$qtTabs} t
                   WHERE t.`module_id` = :mid AND t.`special_access` = 1
                     AND (t.`owner` = :uid OR t.`is_shared` = 1 OR t.`is_default` = 1)
                   ORDER BY t.`sort_order` ASC, t.`id` ASC";
            $stmt = $this->pdo->prepare($sql);
            $rows = [];
            $bind = [':mid' => $moduleId, ':uid' => $context->actorUserId];
            if ($visSql !== '') {
                $bind[':uid_vis'] = $context->actorUserId;
            }
            if ($stmt !== false && $stmt->execute($bind)) {
                /** @var list<array<string, mixed>> $fetched */
                $fetched = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
                $structIds = $this->resolveActorStructureIds($context);
                $rows = array_values(array_filter(
                    $fetched,
                    fn(array $row): bool => $this->isCustomTabVisibleToActor($row, $context, $structIds)
                ));
            }

            return $rows;
        } catch (Exception $e) {
            error_log('[GridTabsQueryService] Error fetching custom tabs: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param list<int>            $actorStructIds
     */
    private function isCustomTabVisibleToActor(array $row, PermissionContext $ctx, array $actorStructIds): bool
    {
        $canManageAll = $this->guard !== null && $this->guard->canAction($ctx, 'manage_grid_tabs', 'engine');
        if ($canManageAll || (int) ($row['owner'] ?? 0) === $ctx->actorUserId) {
            return true;
        }
        if ((int) ($row['is_shared'] ?? 0) !== 1) {
            return (int) ($row['is_default'] ?? 0) === 1;
        }
        $rawCo = $row['co_owners'] ?? null;
        $decoded = is_string($rawCo) && trim($rawCo) !== '' ? json_decode($rawCo, true) : null;

        return !is_array($decoded)
            || $decoded === []
            || array_any($decoded, fn(mixed $tok): bool => $this->matchesCoOwnerToken($tok, $ctx, $actorStructIds));
    }

    /** @param list<int> $actorStructIds */
    private function matchesCoOwnerToken(mixed $token, PermissionContext $ctx, array $actorStructIds): bool
    {
        $val = trim((string) $token);

        return $val === (string) $ctx->actorUserId
            || $val === 'user_' . $ctx->actorUserId
            || (str_starts_with($val, 'struct_') && in_array((int) substr($val, 7), $actorStructIds, true));
    }

    /** @return list<int> */
    private function resolveActorStructureIds(PermissionContext $context): array
    {
        $ids = array_values(array_filter(
            array_map('intval', $context->actorStructureIds),
            static fn(int $i): bool => $i > 0
        ));
        if ($context->actorStructureId !== null && $context->actorStructureId > 0) {
            $ids[] = $context->actorStructureId;
        }
        if ($ids === [] && $context->actorUserId > 0) {
            $activeTier = AppTier::tryFromPrefix($this->tablePrefix) ?? AppTier::from('panel');
            $ids = (new PermissionContextIdentityHydrator())
                ->loadUserStructureIds($this->pdo, $activeTier, $context->actorUserId);
        }

        return array_values(array_unique($ids));
    }

    /** @param list<array<string, mixed>> $rows */
    private function containsTabId(array $rows, int $tabId): bool
    {
        return array_any($rows, static fn(array $r): bool => (int) ($r['id'] ?? 0) === $tabId);
    }

    private function countPrimaryActiveWidgets(int $moduleId, int $actorUserId = 0): int
    {
        if ($moduleId <= 0) {
            return 0;
        }
        try {
            $relTable = $this->tablePrefix . 'core_relation_grid_records';
            $qtRel = SqlIdentifierValidator::quote($relTable);
            $tabClause = SqlTableSchemaHelper::hasColumn($this->pdo, $relTable, 'tab_id')
                ? ' AND (rg.`tab_id` IS NULL OR rg.`tab_id` = 0)'
                : '';
            $visSql = $this->buildVisiblePlacementSqlClause($relTable, 'rg');
            $stmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM {$qtRel} rg WHERE rg.`module_id` = :mod_id AND rg.`is_active` = 1"
                . "{$tabClause}{$visSql}"
            );
            $params = $visSql !== '' ? [':mod_id' => $moduleId, ':uid' => $actorUserId] : [':mod_id' => $moduleId];

            return ($stmt !== false && $stmt->execute($params)) ? (int) $stmt->fetchColumn() : 0;
        } catch (Exception $e) {
            error_log('[GridTabsQueryService] Error counting widgets: ' . $e->getMessage());
            return 0;
        }
    }

    private function buildVisiblePlacementSqlClause(string $relTable, string $alias, string $uidParam = ':uid'): string
    {
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $relTable, 'is_private')) {
            return " AND ({$alias}.`is_private` = 0 OR {$alias}.`owner` = {$uidParam})";
        }

        return SqlTableSchemaHelper::hasColumn($this->pdo, $relTable, 'owner')
            ? " AND ({$alias}.`owner` <= 1 OR {$alias}.`owner` = {$uidParam})"
            : '';
    }

    private function findModuleSafely(string $moduleName): ?ModuleMetadata
    {
        try {
            return $this->metadataRepository->findModule($moduleName);
        } catch (Exception $e) {
            error_log('[GridTabsQueryService] Module lookup fallback: ' . $e->getMessage());
            return null;
        }
    }
}
