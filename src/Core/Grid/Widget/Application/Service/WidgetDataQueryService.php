<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\WidgetMetadata;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Grid\Widget\Application\WidgetAggregationDataServiceInterface;
use App\Core\Grid\Widget\Application\WidgetListQueryServiceInterface;
use App\Core\Grid\Widget\Application\WidgetMapDataServiceInterface;
use App\Core\Grid\Widget\KpiSummaryWidgetRenderer;
use App\Core\Grid\Widget\WidgetRegistryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Admin\Administrator\Infrastructure\Repository\SqlAdminAuthStatisticsRepository;
use PDO;

/**
 * Service responsible for live preview computation and data querying for grid widgets.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class WidgetDataQueryService
{
    private const string ERR_AUTH_AND_GUARD = 'Authentication and permission guard are required for widget queries.';
    private string $tablePrefix;

    public function __construct(
        private MetadataRepositoryInterface           $metadataRepository,
        private WidgetAggregationDataServiceInterface $aggregationService,
        private WidgetListQueryServiceInterface       $listQueryService,
        private PDO                                   $pdo,
        private ?WidgetMapDataServiceInterface        $mapDataService = null,
        private ?PermissionGuard                      $guard = null,
        ?string                                       $tablePrefix = null,
        private ?WidgetRegistryInterface              $widgetRegistry = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
    }

    public function assertPreviewPermission(array $data, PermissionContext $context): void
    {
        $guard = $this->assertAuthenticatedWithGuard($context);
        $sourceModuleName = trim((string) ($data['source_module'] ?? $data['module'] ?? ''));
        if ($sourceModuleName === '') {
            return;
        }
        CrossTierBoundaryGuard::assertModuleTierBoundary($sourceModuleName, $context);

        $srcMod = $this->metadataRepository->findModule($sourceModuleName);
        $guard->assertReadAccess($srcMod, $context);
        if (!$guard->canView($context, $sourceModuleName, $sourceModuleName)) {
            throw new PermissionDeniedException(sprintf('Access denied to module "%s".', $sourceModuleName));
        }
    }

    /**
     * Computes preview data depending on widget type.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function computePreviewData(array $data, PermissionContext $context): array
    {
        $widgetType = (string) ($data['widget_type'] ?? 'custom_chart');

        return match ($widgetType) {
            'custom_list' => ['list_data' => $this->listQueryService->fetchListWidgetData($data, $context)],
            'custom_map'  => ['map_data' => $this->resolveMapPreviewData($data, $context)],
            'custom_kpi'  => ['kpi_data' => $this->computeKpiPayload($data, $context)],
            default       => [
                'chart_data' => $this->aggregationService->computeChartData($data, $context),
                'chart_type' => (string) ($data['chart_type'] ?? 'bar'),
            ],
        };
    }

    /** @param array<string, mixed> $params */
    private function computeKpiPayload(array $params, PermissionContext $context): array
    {
        $kpiRenderer = new KpiSummaryWidgetRenderer(
            $this->pdo,
            $this->metadataRepository,
            new \Twig\Environment(new \Twig\Loader\ArrayLoader()),
            $this->guard,
            null,
            $this->tablePrefix
        );

        return $kpiRenderer->computeKpiData($params, $context);
    }

    /**
     * Resolves map preview data.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function resolveMapPreviewData(array $data, PermissionContext $context): array
    {
        if ($this->mapDataService !== null) {
            return $this->mapDataService->computeMapData($data, $context);
        }

        return [
            'points'      => [],
            'center'      => ['latitude' => 52.0693, 'longitude' => 19.4803],
            'zoom'        => 6,
            'total_count' => 0,
            'module_name' => (string) ($data['source_module'] ?? ''),
        ];
    }

    /**
     * Fetches refreshed data for an existing chart or map widget relation tile.
     *
     * @return array<string, mixed>|null Null if relation record is not found.
     */
    public function getWidgetData(
        int $relationId,
        PermissionContext $context,
        ?string $range = null,
        ?string $labelMode = null
    ): ?array {
        $row = $this->fetchRelationWidgetRow($relationId);
        if ($row === null || !$this->isRelationRowVisibleToActor($row, $context)) {
            return null;
        }

        /** @var array<string, mixed> $params */
        $params = json_decode((string) ($row['widget_params'] ?? '{}'), true) ?? [];
        $params = $this->mergeUserPreferences($relationId, $params, $context);
        if ($labelMode !== null && $labelMode !== '') {
            $params['label_mode'] = $labelMode;
        }
        $category = (string) ($row['category'] ?? '');
        $widgetName = (string) ($row['widget_name'] ?? '');
        $handlerClass = (string) ($row['handler_class'] ?? '');

        return $this->formatWidgetCategoryData($category, $params, $context, $range, $widgetName, $handlerClass);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchRelationWidgetRow(int $relationId): ?array
    {
        $relTable = $this->tablePrefix . 'core_relation_grid_records';
        $widgetTable = $this->tablePrefix . 'core_widget_records';
        $relExtra = '';
        foreach (['owner', 'is_private', 'is_shared', 'shared_with', 'special_access'] as $col) {
            if (SqlTableSchemaHelper::hasColumn($this->pdo, $relTable, $col)) {
                $relExtra .= ", r.`{$col}`";
            }
        }
        $wSysCol = SqlTableSchemaHelper::hasColumn($this->pdo, $widgetTable, 'is_system')
            ? ', w.`is_system`'
            : '';
        $stmt = $this->pdo->prepare("
            SELECT r.`id`, r.`widget_params`{$relExtra}, w.`category`, w.`name` AS `widget_name`,
                   w.`handler_class`{$wSysCol}
            FROM `{$relTable}` r
            LEFT JOIN `{$widgetTable}` w ON w.`id` = r.`widget_id`
            WHERE r.`id` = :id
            LIMIT 1
        ");
        $stmt->execute([':id' => $relationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $row */
    private function isRelationRowVisibleToActor(array $row, PermissionContext $context): bool
    {
        if (isset($row['special_access']) && (int) $row['special_access'] !== 1) {
            return false;
        }
        $owner = isset($row['owner']) ? (int) $row['owner'] : 0;
        $isSystemWidget = !array_key_exists('is_system', $row) || (bool) $row['is_system'];
        $isPrivate = empty($row['is_shared']) && (array_key_exists('is_private', $row)
            ? (bool) $row['is_private']
            : ($owner > 1 || ($owner === 1 && !$isSystemWidget)));

        return !$isPrivate || ($context->actorUserId > 0 && $owner === $context->actorUserId);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function formatWidgetCategoryData(
        string $category,
        array $params,
        PermissionContext $context,
        ?string $range = null,
        string $widgetName = '',
        string $handlerClass = ''
    ): array {
        $activeRange = $range !== null && $range !== '' ? $range : (string) ($params['date_range'] ?? '30d');
        $isKpiWidget = $category === 'kpi'
            && (
                $widgetName === 'custom_kpi'
                || str_starts_with($widgetName, 'stats_')
                || str_contains($handlerClass, 'KpiSummaryWidgetRenderer')
            );

        return match (true) {
            $category === 'map' => ['map_data' => $this->resolveMapPreviewData($params, $context)],
            $category === 'list' || ($params['widget_type'] ?? '') === 'custom_list'
                => ['list_data' => $this->listQueryService->fetchListWidgetData($params, $context)],
            $isKpiWidget => [
                'kpi_data' => $this->computeKpiPayload(['date_range' => $activeRange] + $params, $context),
            ],
            default => $this->formatChartCategoryData($params, $context, $activeRange, $widgetName, $handlerClass),
        };
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function formatChartCategoryData(
        array $params,
        PermissionContext $context,
        string $activeRange,
        string $widgetName,
        string $handlerClass
    ): array {
        $isFailedLogins = $widgetName === 'admin_failed_logins_chart'
            || str_contains($handlerClass, 'FailedLoginsWidgetRenderer');
        $isPasswordResets = $widgetName === 'admin_password_resets_chart'
            || str_contains($handlerClass, 'PasswordResetsWidgetRenderer');
        if ($isFailedLogins || $isPasswordResets) {
            $activeGuard = $this->assertAuthenticatedWithGuard($context);
            if (!$activeGuard->canView($context, 'logs_auth', 'logs_auth')) {
                throw new PermissionDeniedException('Access denied to module "logs_auth".');
            }
            $defaultChartType = $isPasswordResets ? 'horizontal_bar' : 'bar';
            $regData = $this->computeViaRegistry($widgetName, $handlerClass, $params, $activeRange);
            if ($regData === null) {
                $repo = new SqlAdminAuthStatisticsRepository($this->pdo, $this->tablePrefix);
                $twig = new \Twig\Environment(new \Twig\Loader\ArrayLoader());
                $renderer = $isPasswordResets
                    ? new \App\Modules\Admin\Administrator\Presentation\Widgets\PasswordResetsWidgetRenderer(
                        $repo, $twig, $activeGuard
                    )
                    : new \App\Modules\Admin\Administrator\Presentation\Widgets\FailedLoginsWidgetRenderer(
                        $repo, $twig, $activeGuard
                    );
                $regData = $renderer->computeData($params, $activeRange);
            }

            return [
                'chart_data' => $regData,
                'chart_type' => (string) ($params['chart_type'] ?? $defaultChartType),
                'label_mode' => (string) ($params['label_mode'] ?? 'full'),
            ];
        }

        return [
            'chart_data' => $this->aggregationService->computeChartData($params, $context),
            'chart_type' => (string) ($params['chart_type'] ?? 'bar'),
            'label_mode' => (string) ($params['label_mode'] ?? 'full'),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private function computeViaRegistry(
        string $widgetName,
        string $handlerClass,
        array $params,
        string $activeRange
    ): ?array {
        if ($this->widgetRegistry === null) {
            return null;
        }
        $meta = new WidgetMetadata(0, $widgetName, $widgetName, 'chart', $handlerClass);
        $renderer = $this->widgetRegistry->getRenderer($meta);
        if ($renderer !== null && method_exists($renderer, 'computeData')) {
            /** @var array<string, mixed> */
            return $renderer->computeData($params, $activeRange);
        }

        return null;
    }

    /**
     * Merges stored user preference widget parameters if present.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function mergeUserPreferences(int $relationId, array $params, PermissionContext $context): array
    {
        if ($context->actorUserId <= 0) {
            return $params;
        }

        try {
            $actorTier = AppTier::tryFromTierId($context->actorTierId);
            $dataTier = AppTier::tryFromPrefix($this->tablePrefix);
            $isCrossTier = $actorTier !== null && $dataTier !== null && $actorTier !== $dataTier
                && \App\Core\Tier\Application\Service\LocalHostingTierResolver::isLocallyHosted(
                    $actorTier, $this->pdo, 'core_user_preference_records'
                );
            $prefPdo = $this->pdo;
            $prefTable = ($isCrossTier ? $actorTier->prefix() : $this->tablePrefix) . 'core_user_preference_records';
            $sql = "SELECT `preference_value` FROM `{$prefTable}` "
                . "WHERE `user_id` = :user_id AND `preference_key` IN ('grid_widgets_layout', 'grid_layout') ";
            $bindings = [':user_id' => $context->actorUserId];
            if ($isCrossTier) {
                $cols = SqlTableSchemaHelper::getTableColumns($prefPdo, $prefTable);
                if (isset($cols['module_name'])) {
                    $sql .= 'AND `module_name` LIKE :tier_mod_prefix ';
                    $bindings[':tier_mod_prefix'] = $dataTier->value . ':%';
                }
            }
            $sql .= 'ORDER BY `id` DESC LIMIT 1';
            $userPrefStmt = $prefPdo->prepare($sql);
            $userPrefStmt->execute($bindings);
            $prefRow = $userPrefStmt->fetch(PDO::FETCH_ASSOC);
            if ($prefRow && !empty($prefRow['preference_value'])) {
                $prefVal = json_decode((string) $prefRow['preference_value'], true);
                $override = $prefVal['widget_params'][$relationId] ?? null;
                if (is_array($override)) {
                    return array_merge($params, $this->sanitizePreferenceOverride($override, $context));
                }
            }
        } catch (\Exception $e) {
            error_log($e->getMessage());
        }

        return $params;
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private function sanitizePreferenceOverride(array $override, PermissionContext $context): array
    {
        $overrideMod = trim((string) ($override['source_module'] ?? $override['module'] ?? ''));
        if ($overrideMod === '') {
            return $override;
        }
        if ($this->guard === null || !$context->isAuthenticated()) {
            unset($override['source_module'], $override['module']);

            return $override;
        }
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($overrideMod, $context);
            if (!$this->guard->canView($context, $overrideMod, $overrideMod)) {
                unset($override['source_module'], $override['module']);
            }
        } catch (PermissionDeniedException) {
            unset($override['source_module'], $override['module']);
        }

        return $override;
    }

    private function assertAuthenticatedWithGuard(PermissionContext $context): PermissionGuard
    {
        if (!$context->isAuthenticated() || $context->actorUserId <= 0 || $this->guard === null) {
            throw new PermissionDeniedException(self::ERR_AUTH_AND_GUARD);
        }

        return $this->guard;
    }
}
