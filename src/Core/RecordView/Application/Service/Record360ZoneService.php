<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\RecordView\Application\Provider\Record360WorkspaceViewProvider;
use App\Core\RecordView\Domain\Model\RecordViewDefinition;
use App\Core\RecordView\Infrastructure\Repository\SqlRecordViewRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Automation\Checklist\Application\Service\ChecklistEvaluatorService;
use App\Modules\Automation\Checklist\Infrastructure\Repository\SqlChecklistRepository;
use PDO;
use PDOException;

/**
 * Application service authorizing and hydrating lazy Record 360 HTMX zones
 * (`portfolio`, `timeline`, `right-rail`) after enforcing CBAC, BOLA, and Helpdesk tenant isolation.
 */
final readonly class Record360ZoneService
{
    public const array ZONE_TEMPLATES = [
        'portfolio'  => 'engine/record_360/_portfolio_groups.twig',
        'timeline'   => 'engine/record_360/_timeline_360.twig',
        'right-rail' => 'engine/record_360/_right_rail.twig',
    ];

    private Relation360PortfolioHydrator $hydrator;
    private Relation360CatalogLoader $catalog;
    private Relation360RecordQueryHelper $queryHelper;

    public function __construct(
        private ?PDO $pdo,
        private ?PermissionGuard $guard,
        private ?string $defaultPrefix = null,
        ?Relation360PortfolioHydrator $hydrator = null,
        ?Relation360CatalogLoader $catalog = null,
        ?Relation360RecordQueryHelper $queryHelper = null,
    ) {
        $this->catalog = $catalog ?? new Relation360CatalogLoader();
        $this->queryHelper = $queryHelper ?? new Relation360RecordQueryHelper(null, $this->catalog);
        $this->hydrator = $hydrator ?? new Relation360PortfolioHydrator($this->queryHelper);
    }

    /**
     * @return array{
     *     status: int,
     *     template?: string,
     *     variables?: array<string, mixed>
     * }
     */
    public function loadZone(
        string $moduleName,
        int $recordId,
        string $zone,
        PermissionContext $context,
        ?string $level = null,
    ): array {
        $gate = $this->resolveAuthorizedPrefix($moduleName, $recordId, $zone, $context, $level);
        if ($gate['status'] !== 200 || $this->pdo === null || $this->guard === null) {
            return ['status' => $gate['status']];
        }

        $prefix = $gate['prefix'];
        $parent = $this->loadAuthorizedParentRecord(
            $this->pdo, $this->guard, $prefix, $moduleName, $recordId, $context
        );
        if ($parent['status'] !== 200) {
            return ['status' => $parent['status']];
        }

        $row = $parent['row'];
        $modRow = $parent['mod_row'];
        $recordWithConfig = array_merge($row, ['_record_view_config' => $parent['view_config']]);
        $ws = match ($zone) {
            'portfolio'  => $this->hydrator->hydratePortfolioZone(
                $this->pdo, $prefix, $moduleName, $recordId, $recordWithConfig, $context, $this->guard
            ),
            'timeline'   => $this->hydrator->hydrateTimelineZone(
                $this->pdo, $prefix, $moduleName, $recordId, $recordWithConfig, $context, $this->guard
            ),
            default      => $this->hydrator->hydrateRightRailZone(
                $this->pdo, $prefix, $moduleName, $recordId, $recordWithConfig, $context, $this->guard
            ),
        };
        $checklistState = $zone === 'right-rail'
            ? $this->resolveChecklistState($moduleName, $recordId, $row, $context, $prefix)
            : null;

        return [
            'status'    => 200,
            'template'  => self::ZONE_TEMPLATES[$zone],
            'variables' => [
                'ws'              => $ws,
                'module'          => [
                    'name'     => $moduleName,
                    'label'    => (string) ($modRow['label'] ?? ucfirst($moduleName)),
                    'routeUrl' => (string) ($modRow['route_url'] ?? ('/' . $moduleName)),
                ],
                'record_id'       => $recordId,
                'has_checklist'   => $checklistState !== null,
                'checklist_state' => $checklistState,
            ],
        ];
    }

    /**
     * @return array{status: int, prefix: string}
     */
    private function resolveAuthorizedPrefix(
        string $moduleName,
        int $recordId,
        string $zone,
        PermissionContext $context,
        ?string $level,
    ): array {
        $isValidTarget = isset(self::ZONE_TEMPLATES[$zone])
            && $recordId > 0
            && preg_match('/^[a-z0-9_]{1,64}$/', $moduleName) === 1;
        if (!$isValidTarget || !$context->isAuthenticated() || $this->pdo === null || $this->guard === null) {
            return ['status' => $isValidTarget ? 401 : 404, 'prefix' => ''];
        }

        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
            $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($level, $context);
        } catch (PermissionDeniedException) {
            return ['status' => 403, 'prefix' => ''];
        }

        $prefix = $this->resolveActiveTierPrefix($context, $safeLevel ?? $level);
        $canView = $prefix !== AppTier::shop()->prefix() && $this->guard->canView($context, 'module', $moduleName);

        return ['status' => $canView ? 200 : 403, 'prefix' => $prefix];
    }

    /**
     * @return array{
     *     status: int,
     *     row: array<string, mixed>,
     *     mod_row: array<string, mixed>,
     *     view_config: array<string, mixed>
     * }
     */
    private function loadAuthorizedParentRecord(
        PDO $pdo,
        PermissionGuard $guard,
        string $prefix,
        string $moduleName,
        int $recordId,
        PermissionContext $context,
    ): array {
        $modRow = $this->catalog->findActiveModuleRow($pdo, $prefix, $moduleName);
        $table = $this->catalog->resolvePhysicalTable($pdo, $prefix, $moduleName, $modRow);
        [$viewAllowed, $viewConfig] = $table !== null
            ? $this->resolveAuthorizedWorkspaceConfig($pdo, $guard, $moduleName, $prefix, $context)
            : [true, []];
        if (!$viewAllowed) {
            return ['status' => 403, 'row' => [], 'mod_row' => [], 'view_config' => []];
        }
        $extraCols = $this->buildExtraParentColumns($viewConfig);
        $row = ($modRow !== null && $table !== null)
            ? (new RecordSecurityRowReader())->fetch($pdo, $table, $recordId, $extraCols)
            : null;
        if ($modRow === null || $row === null || (int) ($row['special_access'] ?? 1) !== 1) {
            return ['status' => 404, 'row' => [], 'mod_row' => [], 'view_config' => []];
        }

        $subject = $row + ['module_name' => $moduleName, 'module' => $moduleName];
        $allowed = $this->queryHelper->passesHelpdeskCompanyRow($prefix, $moduleName, $row, $context, $guard)
            && $guard->canRecord($context, $subject, 'read');
        $readableRow = $allowed ? $this->filterReadableParentRow($row, $moduleName, $context, $guard) : [];

        return [
            'status'      => $allowed ? 200 : 403,
            'row'         => $readableRow,
            'mod_row'     => $modRow,
            'view_config' => $viewConfig,
        ];
    }

    /**
     * @return array{0: bool, 1: array<string, mixed>}
     */
    private function resolveAuthorizedWorkspaceConfig(
        PDO $pdo,
        PermissionGuard $guard,
        string $moduleName,
        string $prefix,
        PermissionContext $context,
    ): array {
        $viewsTable = $prefix . 'core_record_view_records';
        if (!SqlTableSchemaHelper::hasColumn($pdo, $viewsTable, 'provider_key')) {
            return [true, []];
        }
        $defs = (new SqlRecordViewRepository($pdo, $prefix))->findActiveForModule($moduleName, $prefix);
        $matched = array_find(
            $defs,
            static fn(RecordViewDefinition $d): bool => $d->providerKey === Record360WorkspaceViewProvider::PROVIDER_KEY
        );
        if ($matched === null) {
            return [$defs === [] && !$this->hasAnyConfiguredRecordViews($pdo, $viewsTable), []];
        }
        $actionAllowed = $matched->requiredAction === null
            || $guard->canAction($context, $matched->requiredAction, $moduleName);

        return [$actionAllowed, $matched->config];
    }

    private function hasAnyConfiguredRecordViews(PDO $pdo, string $viewsTable): bool
    {
        try {
            $quoted = \App\Core\Database\Security\SqlIdentifierValidator::quote($viewsTable);
            $stmt = $pdo->query("SELECT 1 FROM {$quoted} LIMIT 1");

            return $stmt !== false && $stmt->fetchColumn() !== false;
        } catch (PDOException $e) {
            error_log('[Record360ZoneService] Record view lookup skipped: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function filterReadableParentRow(
        array $row,
        string $moduleName,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        $filtered = [];
        foreach ($row as $col => $val) {
            if ($col === 'id' || $guard->canField($context, $moduleName, (string) $col, 'read')) {
                $filtered[$col] = $val;
            }
        }

        return $filtered;
    }

    /**
     * @param array<string, mixed> $viewConfig
     * @return list<string>
     */
    private function buildExtraParentColumns(array $viewConfig): array
    {
        $cols = [...array_keys(Relation360RecordQueryHelper::PARENT_FK_MAP), 'currency', 'email', 'phone', 'mobile'];
        foreach (['amount_field', 'status_field'] as $cfgKey) {
            $col = is_string($viewConfig[$cfgKey] ?? null) ? trim($viewConfig[$cfgKey]) : '';
            if ($col !== '') {
                $cols[] = $col;
            }
        }

        return array_values(array_unique($cols));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function resolveChecklistState(
        string $moduleName,
        int $recordId,
        array $row,
        PermissionContext $context,
        string $prefix,
    ): ?array {
        if ($this->pdo === null || $this->guard === null) {
            return null;
        }
        $evaluated = null;
        try {
            $repo = new SqlChecklistRepository($this->pdo, $prefix);
            if ($repo->hasActiveItemsForModule($moduleName, $prefix)) {
                $subject = $row + ['module_name' => $moduleName, 'module' => $moduleName];
                $canUpdate = $this->guard->canAction($context, 'update', $moduleName)
                    && $this->guard->canRecord($context, $subject, 'update');
                $evaluated = (new ChecklistEvaluatorService($repo, pdo: $this->pdo))
                    ->evaluateRecord($moduleName, $recordId, $row, [], $canUpdate, $prefix);
            }
        } catch (PDOException $e) {
            error_log('[Record360ZoneService] ' . $e->getMessage());
        }

        return $evaluated;
    }

    private function resolveActiveTierPrefix(PermissionContext $context, ?string $level): string
    {
        $actorTier = AppTier::tryFromTierId($context->actorTierId);
        if ($actorTier !== null && !$actorTier->isControlPlane()) {
            return $actorTier->prefix();
        }
        $mapped = match (strtolower(trim((string) $level))) {
            'panel'    => AppTier::panel()->prefix(),
            'helpdesk' => AppTier::helpdesk()->prefix(),
            'crm'      => AppTier::crm()->prefix(),
            'shop'     => AppTier::shop()->prefix(),
            default    => null,
        };
        if ($mapped !== null) {
            return $mapped;
        }
        $candidate = ($this->defaultPrefix !== null && TierRegistry::isValidPrefix($this->defaultPrefix))
            ? $this->defaultPrefix
            : trim((new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix());

        return TierRegistry::isValidPrefix($candidate) ? $candidate : AppTier::crm()->prefix();
    }
}
