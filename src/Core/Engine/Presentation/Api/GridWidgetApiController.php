<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\DatabaseErrorSanitizer;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\{ModuleNotFoundException, PermissionDeniedException};
use App\Core\Engine\Domain\Model\{PermissionContext, RelationGridMetadata};
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Presentation\Api\Dto\{
    ResetGridLayoutRequestDto, SaveGridPositionsRequestDto, SaveGridWidgetParamsRequestDto
};
use App\Core\Grid\Widget\Application\Security\GridWidgetAccessGuard;
use App\Core\Grid\Widget\Application\Service\{
    GridTabsQueryService, GridTabsQueryServiceInterface, GridWidgetLayoutManager, WidgetTierContextResolver
};
use App\Core\Grid\Widget\Domain\Model\{GridTabDto, WidgetTierScope};
use App\Core\Grid\Widget\WidgetRegistry;
use App\Core\Preference\Domain\Repository\UserPreferenceRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use PDO;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/** Grid Widget REST API Controller serving GRID layout metadata, tile HTML rendering, and preference updates. */
final readonly class GridWidgetApiController
{
    use ApiResponseTrait;

    public const string PREF_KEY_GRID_LAYOUT = 'grid_widgets_layout';
    private const string ERR_UNAUTHORIZED = 'Unauthorized.';

    private GridWidgetLayoutManager $layoutManager;
    private GridTabsQueryServiceInterface $gridTabsQueryService;
    private PermissionGuard $guard;
    private GridWidgetAccessGuard $accessGuard;
    private string $tablePrefix;
    private WidgetTierContextResolver $tierResolver;
    private RequestValidationService $validationService;

    public function __construct(
        private MetadataRepositoryInterface $metadataRepository,
        private WidgetRegistry $widgetRegistry,
        private ResponseFactoryInterface $responseFactory,
        private object $pdo,
        private ?UserPreferenceRepositoryInterface $userPreferencesRepo = null,
        ?GridWidgetLayoutManager $layoutManager = null,
        ?GridTabsQueryServiceInterface $gridTabsQueryService = null,
        ?PermissionGuard $guard = null,
        ?string $tablePrefix = null,
        private ?TwigEnvironment $twig = null,
        private ?TranslatorInterface $translator = null,
        ?WidgetTierContextResolver $tierResolver = null,
        ?RequestValidationService $validationService = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->layoutManager = $layoutManager
            ?? new GridWidgetLayoutManager($this->widgetRegistry, $pdo, $this->userPreferencesRepo, $this->tablePrefix);
        $this->guard = $guard ?? new PermissionGuard();
        $this->gridTabsQueryService = $gridTabsQueryService
            ?? new GridTabsQueryService($this->metadataRepository, $pdo, $this->tablePrefix, $this->guard);
        $this->accessGuard = new GridWidgetAccessGuard($this->guard);
        $this->tierResolver = $tierResolver ?? new WidgetTierContextResolver();
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    public function actionGridData(
        ServerRequestInterface $request, string $moduleName, PermissionContext $context
    ): ResponseInterface {
        try {
            $scope = $this->tierResolver->resolveScope($request, $context, $this->tablePrefix);
            $rt = $this->resolveRuntime($scope);
            $module = $this->accessGuard->authorizeModuleRead($moduleName, $context, $rt['metadata']);
            $queryParams = $request->getQueryParams();
            $activeTabId = ((int) ($queryParams['tab_id'] ?? 0)) > 0 ? (int) $queryParams['tab_id'] : null;
            $gridTabs = $this->fetchScopedGridTabs($rt['tabs'], $moduleName, $context, $activeTabId);
            $relations = $this->filterRelationsByTab(
                $rt['metadata']->findGridRelationsByModule($module->id), $activeTabId
            );
            $dev = $rt['layout']->extractDeviceClass($request);
            $userLayout = $rt['layout']->resolveUserLayoutState(
                $context->actorUserId, $scope->preferenceModuleKey($moduleName), $dev
            );
            $userPositions = is_array($userLayout['positions'] ?? null) ? $userLayout['positions'] : [];
            $userParams = is_array($userLayout['widget_params'] ?? null) ? $userLayout['widget_params'] : [];
            $isLazy = in_array(strtolower((string) ($queryParams['lazy'] ?? '')), ['1', 'true', 'yes'], true);
            $widgetsData = [];
            foreach ($relations as $rel) {
                if ($this->accessGuard->canViewRelation($rel, $context)) {
                    $safeParams = $this->accessGuard->sanitizeUserParamsOverride($userParams, $rel->id, $context);
                    $widgetsData[] = $rt['layout']->buildWidgetData(
                        $rel, $request, $context, $userPositions, $safeParams, !$isLazy
                    );
                }
            }

            return $this->jsonResponse(['status' => true, 'message' => 'Grid data retrieved successfully.', 'data' => [
                'tier' => $scope->tier->value, 'tab_id' => $activeTabId,
                'module' => [
                    'id' => $module->id, 'name' => $module->name, 'label' => $module->label, 'type' => $module->type,
                ],
                'grid_tabs' => array_map(static fn(GridTabDto $t): array => [
                    'module_name' => $t->moduleName, 'label' => $t->label, 'icon_class' => $t->iconClass,
                    'url' => $t->url, 'is_active' => $t->isActive, 'has_widgets' => $t->hasWidgets,
                    'widget_count' => $t->widgetCount, 'tab_id' => $t->tabId, 'is_custom' => $t->isCustom,
                ], $gridTabs),
                'widgets' => $widgetsData,
            ]]);
        } catch (Exception $e) {
            return $this->handleGridException($e);
        }
    }

    public function actionRenderWidget(
        ServerRequestInterface $request, string $moduleName, int $relationId, PermissionContext $context
    ): ResponseInterface {
        try {
            $scope = $this->tierResolver->resolveScope($request, $context, $this->tablePrefix);
            $rt = $this->resolveRuntime($scope);
            $resolved = $this->resolveRenderableRelation($request, $moduleName, $relationId, $context, $scope, $rt);
            if ($resolved instanceof ResponseInterface) {
                return $resolved;
            }
            $response = $this->responseFactory->createResponse(200);
            $response->getBody()->write($rt['registry']->renderWidget($resolved, $request, $context));

            return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        } catch (Exception $e) {
            return $this->handleGridException($e);
        }
    }

    /**
     * @param array{metadata: MetadataRepositoryInterface, tabs: GridTabsQueryServiceInterface,
     *     layout: GridWidgetLayoutManager, registry: WidgetRegistry} $rt
     */
    private function resolveRenderableRelation(
        ServerRequestInterface $request, string $moduleName, int $relationId,
        PermissionContext $context, WidgetTierScope $scope, array $rt
    ): RelationGridMetadata|ResponseInterface {
        $module = $this->accessGuard->authorizeModuleRead($moduleName, $context, $rt['metadata']);
        $matched = array_find(
            $rt['metadata']->findGridRelationsByModule($module->id),
            static fn($rel): bool => $rel->id === $relationId
        );
        if ($matched === null || !$matched->isVisibleToActor($context->actorUserId, $context->actorStructureIds)) {
            return $this->errorResponse('Widget relation not found.', 404);
        }
        if (!$this->accessGuard->canViewRelation($matched, $context)) {
            return $this->errorResponse('Access denied to auth telemetry.', 403);
        }
        $userLayout = $rt['layout']->resolveUserLayoutState(
            $context->actorUserId, $scope->preferenceModuleKey($moduleName), $rt['layout']->extractDeviceClass($request)
        );
        $userParams = is_array($userLayout['widget_params'] ?? null) ? $userLayout['widget_params'] : [];
        if (isset($userParams[$relationId]) && is_array($userParams[$relationId])) {
            $this->accessGuard->assertSourceModuleOverrideAllowed($userParams[$relationId], $context);
            $matched = $matched->withWidgetParams(array_merge($matched->widgetParams, $userParams[$relationId]));
        }

        return $matched;
    }

    public function actionSavePositions(
        ServerRequestInterface $request, string $moduleName = '', ?PermissionContext $context = null
    ): ResponseInterface {
        if ($context !== null && $context->actorUserId <= 0) {
            return $this->errorResponse(self::ERR_UNAUTHORIZED, 401);
        }
        $validation = $this->validationService->validateRequest($request, SaveGridPositionsRequestDto::class);
        $dto = $validation->getDto();

        return (!$validation->isValid() || !$dto instanceof SaveGridPositionsRequestDto || $dto->items === null)
            ? $this->errorResponse('Invalid grid data format.', 422)
            : $this->persistWidgetPositions($request, $moduleName, $context, $dto);
    }

    private function persistWidgetPositions(
        ServerRequestInterface $request, string $moduleName,
        ?PermissionContext $context, SaveGridPositionsRequestDto $dto
    ): ResponseInterface {
        try {
            $ctxData = $dto->toDeviceContextArray();
            $scope = $context !== null
                ? $this->tierResolver->resolveScope($request, $context, $this->tablePrefix, $ctxData)
                : null;
            $rt = $scope !== null ? $this->resolveRuntime($scope) : $this->defaultRuntime();
            $deviceClass = $rt['layout']->extractDeviceClass($request, $ctxData);
            $userId = $context !== null ? $context->actorUserId : 0;
            if ($this->userPreferencesRepo !== null && $userId > 0 && $moduleName !== '') {
                $this->accessGuard->authorizeModulePreferenceAccess($moduleName, $context);
                $prefKey = $scope !== null ? $scope->preferenceModuleKey($moduleName) : $moduleName;
                $rt['layout']->saveUserPositions($userId, $prefKey, $dto->items, $deviceClass);
            } else {
                if ($context !== null && !$this->accessGuard->canManageDatabasePositions($context)) {
                    return $this->errorResponse('Access denied.', 403);
                }
                $rt['layout']->updateDatabasePositions($dto->items);
                $rt['metadata']->clearCache();
            }

            return $this->jsonResponse([
                'status' => true, 'message' => 'Widget positions updated successfully.', 'data' => [],
            ]);
        } catch (Exception $e) {
            return $this->handleGridException($e);
        }
    }

    public function actionSaveWidgetParams(
        ServerRequestInterface $request, string $moduleName, int $relationId, PermissionContext $context
    ): ResponseInterface {
        $validation = $this->validationService->validateRequest($request, SaveGridWidgetParamsRequestDto::class);
        $dto = $validation->getDto();
        $ctxData = $dto instanceof SaveGridWidgetParamsRequestDto ? $dto->toDeviceContextArray() : [];
        $resolved = $this->guardPreferenceScope($request, $moduleName, $context, $ctxData);
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }
        $newParams = ($validation->isValid() && $dto instanceof SaveGridWidgetParamsRequestDto)
            ? $this->validateWidgetParamsPayload($dto->resolveParams(), $context)
            : $this->errorResponse('Invalid widget parameters format.', 422);
        if ($newParams instanceof ResponseInterface) {
            return $newParams;
        }
        $rt = $this->resolveRuntime($resolved);
        $rt['layout']->saveUserWidgetParams(
            $context->actorUserId, $resolved->preferenceModuleKey($moduleName),
            $relationId, $newParams, $rt['layout']->extractDeviceClass($request, $ctxData)
        );

        return $this->jsonResponse([
            'status' => true, 'message' => 'Widget parameters updated successfully.',
            'data' => ['relation_id' => $relationId, 'widget_params' => $newParams],
        ]);
    }

    /**
     * @param array<string, mixed>|null $newParams
     * @return array<string, mixed>|ResponseInterface
     */
    private function validateWidgetParamsPayload(?array $newParams, PermissionContext $context): array|ResponseInterface
    {
        if ($newParams === null) {
            return $this->errorResponse('Invalid widget parameters format.', 422);
        }
        try {
            $this->accessGuard->assertSourceModuleOverrideAllowed($newParams, $context);
            return $newParams;
        } catch (PermissionDeniedException $e) {
            return $this->errorResponse($e->getMessage(), 403);
        }
    }

    public function actionResetLayout(
        ServerRequestInterface $request, string $moduleName, PermissionContext $context
    ): ResponseInterface {
        return $this->executeReset($request, $moduleName, $context, null);
    }

    public function actionResetSingleWidget(
        ServerRequestInterface $request, string $moduleName, int $relationId, PermissionContext $context
    ): ResponseInterface {
        return $this->executeReset($request, $moduleName, $context, $relationId);
    }

    private function executeReset(
        ServerRequestInterface $request, string $moduleName, PermissionContext $context, ?int $relationId
    ): ResponseInterface {
        $validation = $this->validationService->validateRequest($request, ResetGridLayoutRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof ResetGridLayoutRequestDto) {
            return $this->errorResponse($validation->getFirstError() ?? 'Invalid request payload.', 422);
        }
        $ctxData = $dto->toDeviceContextArray();
        $resolved = $this->guardPreferenceScope($request, $moduleName, $context, $ctxData);
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }
        $rt = $this->resolveRuntime($resolved);
        $dev = $rt['layout']->extractDeviceClass($request, $ctxData);
        $prefKey = $resolved->preferenceModuleKey($moduleName);
        if ($relationId === null) {
            $rt['layout']->resetLayout($context->actorUserId, $prefKey, $dev, $dto->allDevices);
            $msg = 'Widget layout reset to default.';
            $data = [];
        } else {
            $rt['layout']->resetSingleWidget($context->actorUserId, $prefKey, $relationId, $dev, $dto->allDevices);
            $msg = 'Widget reset to default.';
            $data = ['relation_id' => $relationId];
        }

        return $this->jsonResponse(['status' => true, 'message' => $msg, 'data' => $data]);
    }

    public function actionResetAllUserCache(PermissionContext $context): ResponseInterface
    {
        if ($context->actorUserId <= 0) {
            return $this->errorResponse(self::ERR_UNAUTHORIZED, 401);
        }
        $this->layoutManager->resetAllUserCache($context->actorUserId);

        return $this->jsonResponse([
            'status' => true, 'message' => 'All widget cache preferences reset.', 'data' => [],
        ]);
    }

    /** @param array<string, mixed> $body */
    private function guardPreferenceScope(
        ServerRequestInterface $request, string $moduleName, PermissionContext $context, array $body
    ): WidgetTierScope|ResponseInterface {
        if ($context->actorUserId <= 0) {
            return $this->errorResponse(self::ERR_UNAUTHORIZED, 401);
        }
        try {
            $scope = $this->tierResolver->resolveScope($request, $context, $this->tablePrefix, $body);
            $this->accessGuard->authorizeModulePreferenceAccess($moduleName, $context);
            return $scope;
        } catch (PermissionDeniedException $e) {
            return $this->errorResponse($e->getMessage(), 403);
        }
    }

    /**
     * @return array{metadata: MetadataRepositoryInterface, tabs: GridTabsQueryServiceInterface,
     *     layout: GridWidgetLayoutManager, registry: WidgetRegistry}
     */
    private function resolveRuntime(WidgetTierScope $scope): array
    {
        if (!$scope->isCrossTier || !$this->pdo instanceof PDO) {
            return $this->defaultRuntime();
        }
        $s = $this->tierResolver->createScopedRuntime(
            $this->pdo, $scope, $this->guard, $this->twig, $this->userPreferencesRepo, $this->translator
        );
        return [
            'metadata' => $s['metadata'], 'tabs' => $s['tabs'],
            'layout' => $s['layout'], 'registry' => $s['registry'],
        ];
    }

    /** @return array<string, mixed> */
    private function defaultRuntime(): array
    {
        return [
            'metadata' => $this->metadataRepository, 'tabs' => $this->gridTabsQueryService,
            'layout' => $this->layoutManager, 'registry' => $this->widgetRegistry,
        ];
    }

    private function handleGridException(Exception $e): ResponseInterface
    {
        return match (true) {
            $e instanceof PermissionDeniedException => $this->errorResponse($e->getMessage(), 403),
            $e instanceof ModuleNotFoundException => $this->errorResponse($e->getMessage(), 404),
            default => $this->errorResponse(DatabaseErrorSanitizer::sanitizeServerException($e), 500),
        };
    }

    /** @return list<GridTabDto> */
    private function fetchScopedGridTabs(
        GridTabsQueryServiceInterface $tabs, string $mod, PermissionContext $ctx, ?int $tabId
    ): array {
        return $tabs instanceof GridTabsQueryService
            ? $tabs->getGridTabs($mod, $ctx, 'grid', $tabId)
            : $tabs->getGridTabs($mod, $ctx, 'grid');
    }

    /** @return list<RelationGridMetadata> @param list<RelationGridMetadata> $relations */
    private function filterRelationsByTab(array $relations, ?int $tabId): array
    {
        $match = static fn(RelationGridMetadata $r): bool => $tabId !== null
            ? $r->tabId === $tabId : ($r->tabId ?? 0) === 0;
        return array_values(array_filter($relations, $match));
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
}
