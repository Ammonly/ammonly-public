<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Grid\Widget\Application\Service\GridTabsManagementService;
use App\Core\Grid\Widget\Application\Service\GridTabsQueryService;
use App\Core\Grid\Widget\Application\Service\GridTabsQueryServiceInterface;
use App\Core\Grid\Widget\Application\Service\GridWidgetLayoutManager;
use App\Core\Grid\Widget\Application\Service\WidgetCatalogDiscoveryService;
use App\Core\Grid\Widget\Application\Service\WidgetDataQueryService;
use App\Core\Grid\Widget\Application\Service\WidgetPlacementManagementService;
use App\Core\Grid\Widget\Application\Service\WidgetTierContextResolver;
use App\Core\Grid\Widget\Application\WidgetAggregationDataServiceInterface;
use App\Core\Grid\Widget\Application\WidgetListQueryServiceInterface;
use App\Core\Grid\Widget\Application\WidgetMapDataServiceInterface;
use App\Core\Grid\Widget\Domain\Model\WidgetTierScope;
use App\Core\Grid\Widget\WidgetRegistry;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Preference\Domain\Repository\UserPreferenceRepositoryInterface;
use InvalidArgumentException;
use PDO;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Orchestrates tier-scoped Grid Widget runtime services, metadata catalogs, and user layout preferences
 * so Grid Widget API controllers stay completely free of persistence and PDO dependencies.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class GridWidgetRuntimeOrchestrator
{
    public MetadataRepositoryInterface $metadataRepository;
    public ?UserPreferenceRepositoryInterface $userPreferencesRepo;

    public function __construct(
        object $metadataSource,
        private WidgetRegistry $widgetRegistry,
        private object $dbSource,
        private string $tablePrefix,
        ?object $userPreferencesSource = null,
        private ?PermissionGuard $guard = null,
        private ?TwigEnvironment $twig = null,
        private ?TranslatorInterface $translator = null,
        private WidgetTierContextResolver $tierResolver = new WidgetTierContextResolver(),
    ) {
        if (!$metadataSource instanceof MetadataRepositoryInterface) {
            throw new InvalidArgumentException('MetadataRepositoryInterface instance is required.');
        }
        $this->metadataRepository = $metadataSource;
        $this->userPreferencesRepo = $userPreferencesSource instanceof UserPreferenceRepositoryInterface
            ? $userPreferencesSource
            : null;
    }

    public function hasUserPreferencesRepository(): bool
    {
        return $this->userPreferencesRepo !== null;
    }

    public function createLayoutManager(?GridWidgetLayoutManager $override = null): GridWidgetLayoutManager
    {
        return $override ?? new GridWidgetLayoutManager(
            $this->widgetRegistry,
            $this->dbSource,
            $this->userPreferencesRepo,
            $this->tablePrefix
        );
    }

    public function createTabsQueryService(
        ?GridTabsQueryServiceInterface $override = null,
    ): GridTabsQueryServiceInterface {
        return $override ?? new GridTabsQueryService(
            $this->metadataRepository,
            $this->dbSource,
            $this->tablePrefix,
            $this->guard
        );
    }

    public function createTabsManagementService(): ?GridTabsManagementService
    {
        if (!$this->dbSource instanceof PDO) {
            return null;
        }

        return new GridTabsManagementService(
            $this->metadataRepository,
            $this->dbSource,
            $this->guard,
            $this->tablePrefix
        );
    }

    public function createCatalogDiscoveryService(
        string $appProfile,
        ?InstanceContextManagerInterface $instanceContextManager,
        ?WidgetMapDataServiceInterface $mapDataService,
        ?WidgetCatalogDiscoveryService $override = null,
    ): WidgetCatalogDiscoveryService {
        return $override ?? new WidgetCatalogDiscoveryService(
            $this->metadataRepository,
            $this->dbSource,
            $appProfile,
            $instanceContextManager,
            $this->translator,
            $mapDataService,
            $this->guard,
            tablePrefix: $this->tablePrefix
        );
    }

    public function createDataQueryService(
        WidgetAggregationDataServiceInterface $aggregationService,
        WidgetListQueryServiceInterface $listQueryService,
        ?WidgetMapDataServiceInterface $mapDataService,
        ?WidgetDataQueryService $override = null,
    ): WidgetDataQueryService {
        return $override ?? new WidgetDataQueryService(
            $this->metadataRepository,
            $aggregationService,
            $listQueryService,
            $this->dbSource,
            $mapDataService,
            $this->guard,
            tablePrefix: $this->tablePrefix
        );
    }

    public function createPlacementManagementService(
        ?WidgetPlacementManagementService $override = null,
    ): WidgetPlacementManagementService {
        return $override ?? new WidgetPlacementManagementService(
            $this->metadataRepository,
            $this->widgetRegistry,
            $this->dbSource,
            $this->guard,
            tablePrefix: $this->tablePrefix
        );
    }

    /**
     * @return array{
     *     metadata: MetadataRepositoryInterface,
     *     tabs: GridTabsQueryServiceInterface,
     *     layout: GridWidgetLayoutManager,
     *     registry: WidgetRegistry
     * }
     */
    public function resolveLayoutRuntime(
        WidgetTierScope $scope,
        GridTabsQueryServiceInterface $defaultTabs,
        GridWidgetLayoutManager $defaultLayout,
    ): array {
        if (!$scope->isCrossTier || !$this->dbSource instanceof PDO) {
            return [
                'metadata' => $this->metadataRepository,
                'tabs'     => $defaultTabs,
                'layout'   => $defaultLayout,
                'registry' => $this->widgetRegistry,
            ];
        }
        $scoped = $this->tierResolver->createScopedRuntime(
            $this->dbSource,
            $scope,
            $this->guard,
            $this->twig,
            $this->userPreferencesRepo,
            $this->translator
        );

        return [
            'metadata' => $scoped['metadata'],
            'tabs'     => $scoped['tabs'],
            'layout'   => $scoped['layout'],
            'registry' => $scoped['registry'],
        ];
    }

    /**
     * @return array{
     *     scope: WidgetTierScope,
     *     catalog: WidgetCatalogDiscoveryService,
     *     data: WidgetDataQueryService,
     *     placement: WidgetPlacementManagementService
     * }
     */
    public function resolveManagementRuntime(
        WidgetTierScope $scope,
        WidgetCatalogDiscoveryService $defaultCatalog,
        WidgetDataQueryService $defaultData,
        WidgetPlacementManagementService $defaultPlacement,
    ): array {
        if (!$scope->isCrossTier || !$this->dbSource instanceof PDO) {
            return [
                'scope'     => $scope,
                'catalog'   => $defaultCatalog,
                'data'      => $defaultData,
                'placement' => $defaultPlacement,
            ];
        }
        $scoped = $this->tierResolver->createScopedRuntime(
            $this->dbSource,
            $scope,
            $this->guard,
            $this->twig,
            $this->userPreferencesRepo,
            $this->translator
        );

        return [
            'scope'     => $scope,
            'catalog'   => $scoped['catalog'],
            'data'      => $scoped['data'],
            'placement' => $scoped['placement'],
        ];
    }
}
