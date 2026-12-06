<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\{ModuleMetadata, PermissionContext};
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Presentation\Api\Dto\{CreateGridWidgetRequestDto, GridWidgetPreviewRequestDto};
use App\Core\Grid\Widget\Application\Service\{
    GridTabsManagementService, WidgetCatalogDiscoveryService, WidgetDataQueryService,
    WidgetPlacementManagementService, WidgetTierContextResolver
};
use App\Core\Grid\Widget\Application\{
    WidgetAggregationDataServiceInterface, WidgetListQueryServiceInterface, WidgetMapDataServiceInterface
};
use App\Core\Grid\Widget\Domain\Model\WidgetTierScope;
use App\Core\Grid\Widget\WidgetRegistry;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Preference\Domain\Repository\UserPreferenceRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use DomainException;
use PDO;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Grid Widget Management REST API Controller.
 *
 * Provides tier-isolated REST endpoints for widget builder discovery, live preview generation,
 * widget placement creation, hiding, restoration, and deletion.
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class GridWidgetManagementApiController
{
    use ApiResponseTrait;

    /** @var list<string> Operational end-user user SaaS modules. */
    public const array USER_MODULES = WidgetCatalogDiscoveryService::USER_MODULES;

    private WidgetCatalogDiscoveryService $catalogDiscoveryService;
    private WidgetDataQueryService $dataQueryService;
    private WidgetPlacementManagementService $placementService;
    private string $tablePrefix;
    private WidgetTierContextResolver $tierResolver;
    private RequestValidationService $validationService;

    public function __construct(
        private MetadataRepositoryInterface           $metadataRepository,
        private WidgetAggregationDataServiceInterface $aggregationService,
        private WidgetListQueryServiceInterface       $listQueryService,
        private WidgetRegistry                        $widgetRegistry,
        private ResponseFactoryInterface              $responseFactory,
        private object                                $pdo,
        private string                                $appProfile = 'admin',
        private ?InstanceContextManagerInterface      $instanceContextManager = null,
        private ?TranslatorInterface                  $translator = null,
        private ?WidgetMapDataServiceInterface        $mapDataService = null,
        private ?PermissionGuard                      $guard = null,
        ?WidgetCatalogDiscoveryService                $catalogDiscoveryService = null,
        ?WidgetDataQueryService                       $dataQueryService = null,
        ?WidgetPlacementManagementService             $placementService = null,
        ?string                                       $tablePrefix = null,
        private ?TwigEnvironment                      $twig = null,
        private ?UserPreferenceRepositoryInterface    $userPreferencesRepo = null,
        ?WidgetTierContextResolver                    $tierResolver = null,
        ?RequestValidationService                     $validationService = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix($this->appProfile);
        $this->tablePrefix = $resolvedPrefix;
        $this->tierResolver = $tierResolver ?? new WidgetTierContextResolver();
        $this->validationService = $validationService ?? new RequestValidationService();

        $this->catalogDiscoveryService = $catalogDiscoveryService ?? new WidgetCatalogDiscoveryService(
            $this->metadataRepository, $pdo, $this->appProfile, $this->instanceContextManager,
            $this->translator, $this->mapDataService, $this->guard, tablePrefix: $resolvedPrefix
        );
        $this->dataQueryService = $dataQueryService ?? new WidgetDataQueryService(
            $this->metadataRepository, $this->aggregationService, $this->listQueryService,
            $pdo, $this->mapDataService, $this->guard, tablePrefix: $resolvedPrefix
        );
        $this->placementService = $placementService ?? new WidgetPlacementManagementService(
            $this->metadataRepository, $this->widgetRegistry, $pdo, $this->guard, tablePrefix: $resolvedPrefix
        );
    }

    /** Checks whether the specified module is an operational user SaaS module. */
    public static function isUserModule(ModuleMetadata $module): bool
    {
        return WidgetCatalogDiscoveryService::isUserModule($module);
    }

    /** Creates the tier-aware GridTabsApiController sharing this controller's dependencies. */
    public function getGridTabsController(): ?GridTabsApiController
    {
        if (!$this->pdo instanceof PDO) {
            return null;
        }

        return new GridTabsApiController(
            new GridTabsManagementService($this->metadataRepository, $this->pdo, $this->guard, $this->tablePrefix),
            $this->responseFactory,
            null,
            $this->tierResolver
        );
    }

    /** Resolves localized display label for a module. */
    public function resolveModuleLabel(ModuleMetadata $module): string
    {
        return $this->catalogDiscoveryService->resolveModuleLabel($module);
    }

    /** Returns list of modules eligible as widget data sources with their filters. */
    public function actionAvailableSources(
        PermissionContext $context,
        ?ServerRequestInterface $request = null
    ): ResponseInterface {
        try {
            $rt = $this->resolveScopedServices($request, $context);
            $sources = $rt['catalog']->getAvailableSources($context);

            return $this->jsonResponse([
                'status'  => true,
                'message' => 'Available widget sources retrieved.',
                'data'    => ['sources' => $sources],
            ]);
        } catch (PermissionDeniedException $e) {
            return $this->errorResponse($e->getMessage(), 403);
        }
    }

    /** Returns list of available registered widgets from system catalog for current tier context. */
    public function actionCatalogWidgets(
        PermissionContext $context,
        ?ServerRequestInterface $request = null
    ): ResponseInterface {
        try {
            $rt = $this->resolveScopedServices($request, $context);
            $targetModule = null;
            if ($request !== null) {
                $mod = (string) ($request->getQueryParams()['module'] ?? '');
                if ($mod !== '' && $mod !== 'dashboard') {
                    $targetModule = $mod;
                }
            }
            $catalog = $rt['catalog']->getCatalogWidgets($context, $targetModule);

            return $this->jsonResponse([
                'status'  => true,
                'message' => 'Catalog widgets retrieved.',
                'data'    => ['widgets' => $catalog],
            ]);
        } catch (PermissionDeniedException $e) {
            return $this->errorResponse($e->getMessage(), 403);
        }
    }

    /** Returns categorical and numeric fields for the selected source module. */
    public function actionFieldsAndFilters(
        ServerRequestInterface $request,
        PermissionContext $context
    ): ResponseInterface {
        $moduleName = (string) ($request->getQueryParams()['module'] ?? '');
        if ($moduleName === '') {
            return $this->errorResponse('Parameter "module" is required.', 400);
        }

        try {
            $rt = $this->resolveScopedServices($request, $context);
            $data = $rt['catalog']->getFieldsAndFilters($moduleName, $context);
            return $this->jsonResponse(['status' => true, 'data' => $data]);
        } catch (PermissionDeniedException $e) {
            return $this->errorResponse($e->getMessage(), 403);
        }
    }

    /** Generates live preview of chart, list, or map widget. */
    public function actionPreview(ServerRequestInterface $request, PermissionContext $context): ResponseInterface
    {
        $validation = $this->validationService->validateRequest($request, GridWidgetPreviewRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof GridWidgetPreviewRequestDto) {
            return $this->errorResponse($validation->getFirstError() ?? 'Invalid request payload.', 422);
        }
        $data = $dto->toPayloadArray();
        try {
            $rt = $this->resolveScopedServices($request, $context, $data);
            $rt['data']->assertPreviewPermission($data, $context);

            return $this->jsonResponse(['status' => true, 'data' => $rt['data']->computePreviewData($data, $context)]);
        } catch (PermissionDeniedException $e) {
            return $this->errorResponse($e->getMessage(), 403);
        }
    }

    /** Creates and persists a new widget relation tile on the grid. */
    public function actionCreate(ServerRequestInterface $request, PermissionContext $context): ResponseInterface
    {
        $validation = $this->validationService->validateRequest($request, CreateGridWidgetRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof CreateGridWidgetRequestDto) {
            return $this->errorResponse($validation->getFirstError() ?? 'Invalid request payload.', 422);
        }
        $data = $dto->toPayloadArray();
        try {
            $rt = $this->resolveScopedServices($request, $context, $data);
            $result = $rt['placement']->createWidgetPlacement($data, $context, $request);

            return $this->jsonResponse([
                'status' => true, 'message' => 'Widget created successfully.', 'data' => $result,
            ], 201);
        } catch (PermissionDeniedException|DomainException $e) {
            return $this->errorResponse($e->getMessage(), $this->resolveExceptionStatus($e));
        }
    }

    /** Removes a widget relation tile from the grid. */
    public function actionDelete(
        int $relationId,
        PermissionContext $context,
        ?ServerRequestInterface $request = null
    ): ResponseInterface {
        try {
            $rt = $this->resolveScopedServices($request, $context);
            $rt['placement']->deleteWidgetPlacement($relationId, $context);

            return $this->jsonResponse([
                'status'  => true,
                'message' => 'Widget tile removed successfully.',
                'data'    => ['relation_id' => $relationId],
            ]);
        } catch (PermissionDeniedException|DomainException $e) {
            return $this->errorResponse($e->getMessage(), $this->resolveExceptionStatus($e));
        }
    }

    /** Hides a widget relation tile from the grid by setting is_active = 0. */
    public function actionHide(
        int $relationId,
        PermissionContext $context,
        ?ServerRequestInterface $request = null
    ): ResponseInterface {
        try {
            $rt = $this->resolveScopedServices($request, $context);
            $rt['placement']->hideWidgetPlacement($relationId, $context);

            return $this->jsonResponse([
                'status'  => true,
                'message' => 'Widget tile hidden successfully.',
                'data'    => ['relation_id' => $relationId],
            ]);
        } catch (PermissionDeniedException|DomainException $e) {
            return $this->errorResponse($e->getMessage(), $this->resolveExceptionStatus($e));
        }
    }

    /** Retrieves list of hidden widgets for a given target module and user scope. */
    public function actionHiddenWidgets(ServerRequestInterface $request, PermissionContext $context): ResponseInterface
    {
        $moduleName = (string) ($request->getQueryParams()['module'] ?? 'dashboard');
        try {
            $rt = $this->resolveScopedServices($request, $context);
            $hiddenWidgets = $rt['placement']->getHiddenWidgets($moduleName, $context);

            return $this->jsonResponse([
                'status' => true,
                'data'   => [
                    'widgets' => $hiddenWidgets,
                    'count'   => count($hiddenWidgets),
                ],
            ]);
        } catch (PermissionDeniedException|DomainException $e) {
            return $this->errorResponse($e->getMessage(), $this->resolveExceptionStatus($e));
        }
    }

    /** Restores a previously hidden widget relation tile back onto the grid canvas. */
    public function actionRestore(
        int $relationId,
        ServerRequestInterface $request,
        PermissionContext $context
    ): ResponseInterface {
        try {
            $rt = $this->resolveScopedServices($request, $context);
            $result = $rt['placement']->restoreWidgetPlacement($relationId, $context, $request);

            return $this->jsonResponse([
                'status'  => true,
                'message' => 'Widget restored successfully.',
                'data'    => $result,
            ]);
        } catch (PermissionDeniedException|DomainException $e) {
            return $this->errorResponse($e->getMessage(), $this->resolveExceptionStatus($e));
        }
    }

    /** Fetches refreshed data for an existing chart or map widget relation tile. */
    public function actionData(
        int $relationId,
        PermissionContext $context,
        ?ServerRequestInterface $request = null
    ): ResponseInterface {
        $range = null;
        $labelMode = null;
        if ($request !== null) {
            $queryParams = $request->getQueryParams();
            $range = isset($queryParams['range']) ? (string) $queryParams['range'] : null;
            $labelMode = isset($queryParams['label_mode']) ? (string) $queryParams['label_mode'] : null;
        }

        try {
            $rt = $this->resolveScopedServices($request, $context);
            $data = $rt['data']->getWidgetData($relationId, $context, $range, $labelMode);
            if ($data === null) {
                return $this->errorResponse('Widget relation not found.', 404);
            }

            return $this->jsonResponse(['status' => true, 'data' => $data]);
        } catch (PermissionDeniedException $e) {
            return $this->errorResponse($e->getMessage(), 403);
        }
    }

    /**
     * @param array<string, mixed> $body
     * @return array{
     *     scope: WidgetTierScope, catalog: WidgetCatalogDiscoveryService,
     *     data: WidgetDataQueryService, placement: WidgetPlacementManagementService
     * }
     * @throws PermissionDeniedException
     */
    private function resolveScopedServices(
        ?ServerRequestInterface $request, PermissionContext $context, array $body = []
    ): array {
        $scope = $this->tierResolver->resolveScope($request, $context, $this->tablePrefix, $body);
        if (!$scope->isCrossTier || !$this->pdo instanceof PDO) {
            return [
                'scope' => $scope, 'catalog' => $this->catalogDiscoveryService,
                'data' => $this->dataQueryService, 'placement' => $this->placementService,
            ];
        }
        $s = $this->tierResolver->createScopedRuntime(
            $this->pdo, $scope, $this->guard, $this->twig, $this->userPreferencesRepo, $this->translator
        );
        return ['scope' => $scope, 'catalog' => $s['catalog'], 'data' => $s['data'], 'placement' => $s['placement']];
    }

    /** @param array<string, mixed> $payload */
    private function jsonResponse(array $payload, int $status = 200): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write((string) json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    private function errorResponse(string $message, int $status = 400): ResponseInterface
    {
        return $this->jsonResponse(['status' => false, 'message' => $message, 'data' => []], $status);
    }

    private function resolveExceptionStatus(PermissionDeniedException|DomainException $e): int
    {
        if ($e instanceof PermissionDeniedException) {
            return 403;
        }
        $code = (int) $e->getCode();

        return $code > 0 ? $code : 404;
    }
}
