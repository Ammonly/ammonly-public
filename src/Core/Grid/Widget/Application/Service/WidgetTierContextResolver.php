<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Engine\Application\Query\Clause\UniversalFilterClauseBuilder;
use App\Core\Engine\Application\Query\RelationResolver;
use App\Core\Engine\Application\Query\UniversalQueryBuilder;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Repository\SqlMetadataRepository;
use App\Core\Grid\Widget\Application\WidgetAggregationDataService;
use App\Core\Grid\Widget\Application\WidgetListQueryService;
use App\Core\Grid\Widget\Application\WidgetMapDataService;
use App\Core\Grid\Widget\ChartWidgetRenderer;
use App\Core\Grid\Widget\Domain\Model\WidgetTierScope;
use App\Core\Grid\Widget\KpiSummaryWidgetRenderer;
use App\Core\Grid\Widget\ListWidgetRenderer;
use App\Core\Grid\Widget\MapWidgetRenderer;
use App\Core\Grid\Widget\ProcessAnalyticsWidgetRenderer;
use App\Core\Grid\Widget\ProcessRhythmWidgetRenderer;
use App\Core\Grid\Widget\WidgetRegistry;
use App\Core\Preference\Domain\Repository\UserPreferenceRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Twig\Loader\ArrayLoader;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Resolves validated 4-tier scope (`panel`, `helpdesk`, `crm`, `shop`) for Dashboard and Grid
 * Widget endpoints and constructs isolated per-tier widget runtime services on demand.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class WidgetTierContextResolver
{
    public function __construct(
        private ?TierScopedWidgetRegistryFactoryInterface $registryFactory = null
    ) {
    }

    /**
     * Resolves and authorizes the active widget tier scope from request query/header/body or Panel session.
     *
     * @param array<string, mixed> $body Optional parsed request payload.
     * @throws PermissionDeniedException When a non-Panel actor requests another tier or an unknown tier is passed.
     */
    public function resolveScope(
        ?ServerRequestInterface $request,
        PermissionContext $context,
        ?string $hostPrefix = null,
        array $body = [],
        bool $allowSessionFallback = true
    ): WidgetTierScope {
        $resolvedHostPrefix = $hostPrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $hostTier = AppTier::tryFromPrefix($resolvedHostPrefix) ?? AppTier::from('panel');
        $rawTier = $this->extractRequestedTier($request, $body);
        $explicitlyRequested = $rawTier !== null && $rawTier !== '';

        $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($rawTier, $context);
        if ($explicitlyRequested) {
            $parsedExplicit = $safeLevel !== null ? AppTier::tryFromProfile($safeLevel) : null;
            if ($parsedExplicit === null) {
                throw new PermissionDeniedException(sprintf('Invalid or unsupported tier "%s".', $rawTier));
            }
            $effectivePrefix = $parsedExplicit->prefix();

            return new WidgetTierScope(
                tier: $parsedExplicit,
                tablePrefix: $effectivePrefix,
                isCrossTier: $effectivePrefix !== $resolvedHostPrefix,
                explicitlyRequested: true
            );
        }

        if (
            $allowSessionFallback
            && $hostTier->isControlPlane()
            && TierRegistry::isValidPrefix($resolvedHostPrefix)
            && $context->isAuthenticated()
            && $context->actorTierId === AppTier::from('panel')->tierId()
        ) {
            $sessionLevel = SystemLevelResolver::resolveSessionLevel($resolvedHostPrefix);
            $sessionTier = $sessionLevel !== null ? AppTier::tryFromProfile($sessionLevel) : null;
            if ($sessionTier !== null) {
                return new WidgetTierScope(
                    tier: $sessionTier,
                    tablePrefix: $sessionTier->prefix(),
                    isCrossTier: $sessionTier->prefix() !== $resolvedHostPrefix,
                    explicitlyRequested: false
                );
            }
        }

        return new WidgetTierScope(
            tier: $hostTier,
            tablePrefix: $resolvedHostPrefix,
            isCrossTier: false,
            explicitlyRequested: false
        );
    }

    /**
     * Extracts raw requested tier string from query params, parsed body, or X-Admin-Tier header.
     *
     * @param array<string, mixed> $body
     */
    public function extractRequestedTier(?ServerRequestInterface $request, array $body = []): ?string
    {
        $query = $request !== null ? $request->getQueryParams() : [];
        $candidates = [
            $query['tier'] ?? $query['level'] ?? null,
            $body['tier'] ?? $body['level'] ?? null,
            $request?->getHeaderLine('X-Admin-Tier'),
        ];

        foreach ($candidates as $candidate) {
            if ((is_string($candidate) || is_int($candidate)) && trim((string) $candidate) !== '') {
                return trim((string) $candidate);
            }
        }

        return null;
    }

    /** Creates a tier-scoped SQL metadata repository targeting the scope's physical prefix. */
    public function createScopedMetadataRepository(PDO $pdo, WidgetTierScope $scope): SqlMetadataRepository
    {
        $tierPdo = $this->resolveScopedPdo($pdo, $scope);

        return new SqlMetadataRepository($tierPdo, null, null, null, $scope->tablePrefix);
    }

    /** Creates a tier-scoped GridTabsQueryService targeting the scope's physical prefix. */
    public function createScopedTabsQueryService(
        PDO $pdo,
        WidgetTierScope $scope,
        ?SqlMetadataRepository $metadataRepo = null,
        ?PermissionGuard $guard = null
    ): GridTabsQueryService {
        $tierPdo = $this->resolveScopedPdo($pdo, $scope);
        $repo = $metadataRepo ?? new SqlMetadataRepository($tierPdo, null, null, null, $scope->tablePrefix);

        return new GridTabsQueryService($repo, $tierPdo, $scope->tablePrefix, $guard, $scope->tierQueryValue());
    }

    /**
     * Builds an isolated set of tier-scoped widget runtime collaborators for cross-tier operations.
     *
     * @return array{
     *     metadata: SqlMetadataRepository,
     *     tabs: GridTabsQueryService,
     *     layout: GridWidgetLayoutManager,
     *     registry: WidgetRegistry,
     *     catalog: WidgetCatalogDiscoveryService,
     *     data: WidgetDataQueryService,
     *     placement: WidgetPlacementManagementService
     * }
     */
    public function createScopedRuntime(
        PDO $pdo,
        WidgetTierScope $scope,
        ?PermissionGuard $guard = null,
        ?TwigEnvironment $twig = null,
        ?UserPreferenceRepositoryInterface $userPreferencesRepo = null,
        ?TranslatorInterface $translator = null
    ): array {
        $effectiveTwig = $twig ?? new TwigEnvironment(new ArrayLoader());
        $tierPdo = $this->resolveScopedPdo($pdo, $scope);
        $prefix = $scope->tablePrefix;
        $metadata = new SqlMetadataRepository($tierPdo, null, null, null, $prefix);

        $filterBuilder = new UniversalFilterClauseBuilder(pdo: $tierPdo, guard: $guard);
        $queryBuilder = new UniversalQueryBuilder($tierPdo, new RelationResolver($tierPdo), $filterBuilder);
        $aggregationService = new WidgetAggregationDataService(
            pdo: $tierPdo,
            metadataRepository: $metadata,
            filterBuilder: $filterBuilder,
            guard: $guard
        );
        $listQueryService = new WidgetListQueryService($metadata, $queryBuilder, $guard);
        $mapDataService = new WidgetMapDataService(
            pdo: $tierPdo,
            metadataRepository: $metadata,
            filterBuilder: $filterBuilder,
            guard: $guard
        );

        $activeGuard = $guard ?? new PermissionGuard(
            new \App\Core\Access\Infrastructure\Repository\SqlAccessRepository($tierPdo, tablePrefix: $prefix),
            new \App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository(
                $tierPdo,
                tablePrefix: $prefix
            )
        );
        $registry = $this->registryFactory !== null
            ? $this->registryFactory->createForScope(
                $tierPdo,
                $scope,
                ['aggregation' => $aggregationService, 'list' => $listQueryService, 'map' => $mapDataService],
                $effectiveTwig,
                $activeGuard,
                $userPreferencesRepo
            )
            : new WidgetRegistry([
                new ChartWidgetRenderer($aggregationService, $effectiveTwig, $activeGuard),
                new KpiSummaryWidgetRenderer($tierPdo, $metadata, $effectiveTwig, $activeGuard, null, $prefix),
                new ListWidgetRenderer($listQueryService, $effectiveTwig),
                new MapWidgetRenderer($mapDataService, $effectiveTwig),
                new ProcessRhythmWidgetRenderer($tierPdo, $activeGuard, $prefix),
                new ProcessAnalyticsWidgetRenderer($tierPdo, $activeGuard, $prefix),
            ]);

        return [
            'metadata'  => $metadata,
            'tabs'      => new GridTabsQueryService(
                $metadata,
                $tierPdo,
                $prefix,
                $activeGuard,
                $scope->tierQueryValue()
            ),
            'layout'    => new GridWidgetLayoutManager($registry, $tierPdo, $userPreferencesRepo, $prefix),
            'registry'  => $registry,
            'catalog'   => new WidgetCatalogDiscoveryService(
                metadataRepository: $metadata,
                pdo: $tierPdo,
                appProfile: $scope->tier->value,
                instanceContextManager: null,
                translator: $translator,
                mapDataService: $mapDataService,
                guard: $guard,
                tablePrefix: $prefix
            ),
            'data'      => new WidgetDataQueryService(
                metadataRepository: $metadata,
                aggregationService: $aggregationService,
                listQueryService: $listQueryService,
                pdo: $tierPdo,
                mapDataService: $mapDataService,
                guard: $guard,
                tablePrefix: $prefix
            ),
            'placement' => new WidgetPlacementManagementService(
                metadataRepository: $metadata,
                widgetRegistry: $registry,
                pdo: $tierPdo,
                guard: $guard,
                tablePrefix: $prefix
            ),
        ];
    }

    private function resolveScopedPdo(PDO $pdo, WidgetTierScope $scope): PDO
    {
        unset($scope);

        return $pdo;
    }
}
