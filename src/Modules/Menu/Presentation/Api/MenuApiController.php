<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Menu\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\{
    Application\Security\PermissionGuard, Domain\Exception\ValidationException,
    Domain\Model\PermissionContext, Domain\Repository\MetadataRepositoryInterface,
};
use App\Core\Grid\GridRequest;
use App\Core\Instance\{
    Application\Service\InstanceContextManagerInterface, Domain\Exception\RemoteInstanceApiException,
};
use App\Core\Tier\{Application\Service\TierPrefixResolver, Domain\Model\AppTier};
use App\Modules\Menu\Application\DTO\{MenuItemMutationDto, MenuMoveRequestDto, MenuReorderRequestDto};
use App\Modules\Menu\Application\Service\{
    MenuCrossTierProxy, MenuManagementService, MenuManagementServiceInterface,
    MenuRecordsQueryService, MenuTreeBuilderInterface, MenuTreeBuilderService,
};
use App\Modules\Menu\Domain\Repository\MenuRepositoryInterface;
use App\Modules\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use App\Shared\Infrastructure\{Http\ApiResponseTrait, Validation\RequestValidationService};
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/** Menu Tree & Management REST API Controller. */
final readonly class MenuApiController
{
    use ApiResponseTrait;

    private const string CACHE_CONTROL_HEADER = 'private, max-age=300, must-revalidate';
    private const string ERR_CROSS_TIER_MUTATION = 'Cross-tier menu mutation denied.';

    private ?InstanceContextManagerInterface $instanceContextManager;
    private ?ProfilePermissionRepositoryInterface $profileRepo;
    private ?PermissionGuard $permissionGuard;
    private ?MenuTreeBuilderInterface $customTreeBuilder;
    private MenuTreeBuilderInterface $treeBuilder;
    private MenuManagementServiceInterface $managementService;
    private MenuRecordsQueryService $recordsQueryService;
    private MenuCrossTierProxy $crossTierProxy;
    private RequestValidationService $validator;
    private ?SessionInterface $session;
    private string $tablePrefix;
    private string $appProfile;
    private int $localTierId;

    public function __construct(
        private ResponseFactoryInterface $responseFactory, private MenuRepositoryInterface $menuRepository,
        private object $pdo, public TwigEnvironment $twig, ?string $tablePrefix = null,
        private ?MetadataRepositoryInterface $metadataRepo = null, mixed ...$options,
    ) {
        [$ctxMgr, $rawProfile] = [$options['instanceContextManager'] ?? $options[0] ?? null,
            $options['appProfile'] ?? $options[1] ?? null];
        $this->instanceContextManager = $ctxMgr instanceof InstanceContextManagerInterface ? $ctxMgr : null;
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->appProfile = is_string($rawProfile) && $rawProfile !== ''
            ? $rawProfile : (new TierPrefixResolver())->resolveTier()->value;
        $localTier = AppTier::tryFromPrefix($this->tablePrefix) ?? AppTier::fromProfile($this->appProfile);
        $this->localTierId = $localTier->tierId();
        $profRepo = $options['profileRepo'] ?? null;
        $this->profileRepo = $profRepo instanceof ProfilePermissionRepositoryInterface ? $profRepo : null;
        $guard = $options['permissionGuard'] ?? null;
        $this->permissionGuard = $guard instanceof PermissionGuard ? $guard : null;
        $sess = $options['session'] ?? null;
        $this->session = $sess instanceof SessionInterface
            ? $sess : SecurityAndTemplateConfigurator::getActiveSession();
        $tb = ($options['treeBuilder'] ?? null) instanceof MenuTreeBuilderInterface ? $options['treeBuilder'] : null;
        $this->customTreeBuilder = $tb;
        $this->treeBuilder = $tb ?? new MenuTreeBuilderService(
            $this->menuRepository, $this->metadataRepo, $this->profileRepo, null, $this->session, $this->permissionGuard
        );
        $mgmt = $options['managementService'] ?? null;
        $this->managementService = $mgmt instanceof MenuManagementServiceInterface
            ? $mgmt : new MenuManagementService($this->pdo, activeTier: $localTier);
        $rec = $options['recordsQueryService'] ?? null;
        $this->recordsQueryService = $rec instanceof MenuRecordsQueryService
            ? $rec : new MenuRecordsQueryService($this->pdo, $this->tablePrefix);
        $px = $options['crossTierProxy'] ?? null;
        $this->crossTierProxy = $px instanceof MenuCrossTierProxy
            ? $px : new MenuCrossTierProxy($this->pdo, localTier: $localTier);
        $val = $options['validator'] ?? null;
        $this->validator = $val instanceof RequestValidationService ? $val : new RequestValidationService();
    }

    /** Handles /api/v1/menu/tree REST API request. */
    public function tree(?ServerRequestInterface $request = null): ResponseInterface
    {
        if (!$this->isTreeRequestAuthenticated($request)) {
            return $this->jsonError($this->responseFactory, 'Authentication required.', 401);
        }
        $effectiveProfile = ($this->instanceContextManager !== null && $this->instanceContextManager->isRemote())
            ? AppTier::crm()->value : $this->appProfile;
        $tree = $this->resolveTreeBuilder($request)->buildMenuTree($effectiveProfile);
        $json = json_encode(['success' => true, 'data' => $tree, 'tree' => $tree], JSON_THROW_ON_ERROR);
        $etag = '"' . hash('sha256', $json) . '"';
        if ($request !== null && $request->getHeaderLine('If-None-Match') === $etag) {
            return $this->responseFactory->createResponse(304)
                ->withHeader('ETag', $etag)->withHeader('Cache-Control', self::CACHE_CONTROL_HEADER);
        }
        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($json);

        return $response->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('ETag', $etag)->withHeader('Cache-Control', self::CACHE_CONTROL_HEADER);
    }

    public function records(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        $auth = $this->authorizeAndResolve($ctx, 'view', $request);
        if ($auth instanceof ResponseInterface) {
            return $auth;
        }
        $payload = $this->recordsQueryService->fetchRecords(GridRequest::fromRequest($request, 'sort_order'), $auth);
        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write((string) json_encode($payload, JSON_UNESCAPED_SLASHES));

        return $response->withHeader('Content-Type', 'application/json');
    }

    public function manageTree(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        $effective = $this->authorizeAndResolve($ctx, 'view', $request);
        if ($effective instanceof ResponseInterface) {
            return $effective;
        }
        $params = $request->getQueryParams();
        $rawTier = isset($params['tier_id'])
            ? (int) $params['tier_id'] : $this->crossTierProxy->resolveTargetTierId($request, [], $this->localTierId);
        $tierId = ($rawTier >= 1 && AppTier::tryFromTierId($rawTier) !== null) ? $rawTier : 1;
        if (!$this->isCrossTierAllowed($effective, $tierId)) {
            return $this->jsonError($this->responseFactory, 'Cross-tier menu access denied.', 403);
        }

        return $this->executeMenuMutation(
            fn(): array => $this->crossTierProxy->manageTree($tierId, $effective)
                ?? $this->managementService->getManageTree($tierId),
            'Failed to load menu management tree.'
        );
    }

    public function createItem(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        $prepared = $this->prepareValidatedMutation($request, $ctx, 'create', MenuItemMutationDto::class);
        if ($prepared instanceof ResponseInterface) {
            return $prepared;
        }
        [$effective, $dto, $sanitized] = $prepared;
        $body = $dto->filterProvidedPayload($sanitized);
        $targetTierId = $this->crossTierProxy->resolveTargetTierId($request, $body, $effective->actorTierId);
        if (!$this->isCrossTierAllowed($effective, $targetTierId)) {
            return $this->jsonError($this->responseFactory, self::ERR_CROSS_TIER_MUTATION, 403);
        }
        [$body['target_tier_id'], $body['created_by'], $body['owner']] = [
            $targetTierId, $effective->actorUserId, $effective->actorUserId,
        ];

        return $this->executeMenuMutation(
            fn(): array => $this->crossTierProxy->createItem($targetTierId, $body, $effective)
                ?? $this->managementService->createItem($body, $effective),
            'Invalid menu item request.', 201
        );
    }

    public function updateItem(
        ServerRequestInterface $request, int $id, ?PermissionContext $ctx = null,
    ): ResponseInterface {
        $prepared = $this->prepareValidatedMutation($request, $ctx, 'edit', MenuItemMutationDto::class);
        if ($prepared instanceof ResponseInterface) {
            return $prepared;
        }
        [$effective, $dto, $sanitized] = $prepared;
        $body = $dto->filterProvidedPayload($sanitized);
        $targetTierId = $this->crossTierProxy->resolveTargetTierId($request, $body, $this->localTierId);
        if (!$this->isCrossTierAllowed($effective, $targetTierId)) {
            return $this->jsonError($this->responseFactory, self::ERR_CROSS_TIER_MUTATION, 403);
        }

        return $this->executeMenuMutation(
            fn(): array => $this->crossTierProxy->updateItem($id, $targetTierId, $body, $effective)
                ?? $this->managementService->updateItem($id, $body, $effective),
            'Invalid menu item update request.'
        );
    }

    public function deleteItem(
        int $id, ?PermissionContext $ctx = null, ?ServerRequestInterface $request = null,
    ): ResponseInterface {
        $effective = $this->authorizeAndResolve($ctx, 'delete', $request);
        if ($effective instanceof ResponseInterface) {
            return $effective;
        }
        $targetTierId = $this->crossTierProxy->resolveTargetTierId($request, [], $this->localTierId);

        return $this->isCrossTierAllowed($effective, $targetTierId)
            ? $this->executeDeleteOperation($id, $targetTierId, $effective)
            : $this->jsonError($this->responseFactory, self::ERR_CROSS_TIER_MUTATION, 403);
    }

    public function reorder(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        $prepared = $this->prepareValidatedMutation($request, $ctx, 'edit', MenuReorderRequestDto::class);
        if ($prepared instanceof ResponseInterface) {
            return $prepared;
        }
        [$effective, $dto, $sanitized] = $prepared;
        $items = $dto->resolveItems($sanitized);
        $firstTier = isset($items[0]['target_tier_id'])
            ? ['target_tier_id' => $items[0]['target_tier_id']] : $sanitized;
        $targetTierId = $this->crossTierProxy->resolveTargetTierId($request, $firstTier, $this->localTierId);
        if (!$this->isCrossTierAllowed($effective, $targetTierId)) {
            return $this->jsonError($this->responseFactory, self::ERR_CROSS_TIER_MUTATION, 403);
        }

        return $this->executeMenuMutation(
            fn(): array => $this->crossTierProxy->reorder($targetTierId, $items, $effective)
                ?? ['reordered' => $this->managementService->reorder($items, $effective)],
            'Invalid menu reorder request.'
        );
    }

    public function moveItem(
        ServerRequestInterface $request, int $id, ?PermissionContext $ctx = null,
    ): ResponseInterface {
        $prepared = $this->prepareValidatedMutation($request, $ctx, 'edit', MenuMoveRequestDto::class);
        if ($prepared instanceof ResponseInterface) {
            return $prepared;
        }
        [$effective, $dto, $sanitized] = $prepared;
        $targetTierId = $this->crossTierProxy->resolveTargetTierId($request, $sanitized, $this->localTierId);
        if (!$this->isCrossTierAllowed($effective, $targetTierId)) {
            return $this->jsonError($this->responseFactory, self::ERR_CROSS_TIER_MUTATION, 403);
        }

        return $this->executeMenuMutation(
            fn(): array => $this->crossTierProxy->moveItem($id, $targetTierId, $dto->direction, $effective)
                ?? $this->managementService->move($id, $dto->direction, $effective),
            'Invalid menu move request.'
        );
    }

    private function executeDeleteOperation(int $id, int $targetTierId, PermissionContext $ctx): ResponseInterface
    {
        try {
            $deleted = $this->crossTierProxy->deleteItem($id, $targetTierId, $ctx)
                ?? $this->managementService->deleteItem($id, $ctx);
            $response = $deleted
                ? $this->jsonSuccess($this->responseFactory, ['id' => $id, 'deleted' => true])
                : $this->jsonError($this->responseFactory, 'Item not found.', 404);
        } catch (\InvalidArgumentException $e) {
            error_log('[MenuApiController::deleteItem] ' . $e->getMessage());
            $response = $this->jsonError($this->responseFactory, 'Menu item deletion denied.', 403);
        } catch (RemoteInstanceApiException $e) {
            $response = $this->mapRemoteException($e, 'Menu item deletion failed.');
        }

        return $response;
    }

    /**
     * @template T of object
     * @param class-string<T> $dtoClass
     * @return array{0: PermissionContext, 1: T, 2: array<string, mixed>}|ResponseInterface
     */
    private function prepareValidatedMutation(
        ServerRequestInterface $req, ?PermissionContext $ctx, string $action, string $dtoClass,
    ): array|ResponseInterface {
        $effective = $this->authorizeAndResolve($ctx, $action, $req);
        if ($effective instanceof ResponseInterface) {
            return $effective;
        }
        $validated = $this->validator->validateRequest($req, $dtoClass);
        if (!$validated->isValid || !$validated->dto instanceof $dtoClass) {
            return $this->jsonError($this->responseFactory, 'Validation failed.', 422, $validated->getErrors());
        }

        return [$effective, $validated->dto, $this->validator->extractSanitizedBody($req)];
    }

    /** @param callable(): array<string, mixed> $op */
    private function executeMenuMutation(callable $op, string $err, int $okCode = 200): ResponseInterface
    {
        try {
            $response = $this->jsonSuccess($this->responseFactory, $op(), $okCode);
        } catch (ValidationException $e) {
            $response = $this->jsonError($this->responseFactory, 'Validation failed.', 422, $e->getErrors());
        } catch (RemoteInstanceApiException $e) {
            $response = $this->mapRemoteException($e, $err);
        } catch (\Exception $e) {
            error_log('[MenuApiController] ' . $e->getMessage());
            $response = $this->jsonError($this->responseFactory, $err, 400);
        }

        return $response;
    }

    private function mapRemoteException(RemoteInstanceApiException $e, string $fallback): ResponseInterface
    {
        error_log('[MenuApiController::remote] ' . $e->getMessage());
        $status = in_array($e->getCode(), [400, 401, 403, 404, 422], true) ? $e->getCode() : 502;
        $msg = $status === 502 ? 'Remote menu node is temporarily unreachable.' : $fallback;

        return $this->jsonError($this->responseFactory, $msg, $status);
    }

    private function isTreeRequestAuthenticated(?ServerRequestInterface $request): bool
    {
        $reqCtx = $request?->getAttribute('permission_context');
        if ($reqCtx instanceof PermissionContext && $reqCtx->isAuthenticated()) {
            return true;
        }
        $user = ($this->session !== null && $this->session->has('user')) ? $this->session->get('user') : null;

        return is_array($user) && ((int) ($user['id'] ?? 0) > 0);
    }

    private function resolveTreeBuilder(?ServerRequestInterface $request): MenuTreeBuilderInterface
    {
        $reqCtx = $request?->getAttribute('permission_context');
        if ($this->customTreeBuilder !== null || !$reqCtx instanceof PermissionContext || !$reqCtx->isAuthenticated()) {
            return $this->treeBuilder;
        }

        return new MenuTreeBuilderService(
            menuRepository: $this->menuRepository, metadataRepo: $this->metadataRepo,
            profileRepo: $this->profileRepo, session: $this->session, permissionGuard: $this->permissionGuard,
            resolvedUser: ['id' => $reqCtx->actorUserId, 'is_superuser' => $reqCtx->isSuperuser,
                'profile_id' => $reqCtx->actorProfileId],
        );
    }

    private function isCrossTierAllowed(?PermissionContext $ctx, int $targetTierId): bool
    {
        $actorTier = $ctx !== null
            ? (AppTier::tryFromTierId($ctx->actorTierId) ?? AppTier::fromProfile($this->appProfile))
            : AppTier::fromProfile($this->appProfile);

        return $actorTier->supportsMultiTierManagement() || $targetTierId === $actorTier->tierId();
    }

    private function authorizeAndResolve(
        ?PermissionContext $ctx, string $action, ?ServerRequestInterface $request = null,
    ): PermissionContext|ResponseInterface {
        $reqCtx = $request?->getAttribute('permission_context');
        $effective = $ctx ?? ($reqCtx instanceof PermissionContext ? $reqCtx : null);
        if ($effective === null || !$effective->isAuthenticated()) {
            return $this->jsonError($this->responseFactory, 'Authentication required.', 401);
        }
        if ($this->isVerifiedWorkloadPanelS2S($request) || $this->checkLocalMenuPermission($effective, $action)) {
            return $effective;
        }

        return $this->jsonError($this->responseFactory, 'Access denied to menu management.', 403);
    }

    private function isVerifiedWorkloadPanelS2S(?ServerRequestInterface $request): bool
    {
        if ($request === null || AppTier::fromProfile($this->appProfile)->isControlPlane()) {
            return false;
        }
        $issuer = $request->getAttribute('issuer_tier');
        $controlPlane = AppTier::controlPlane();
        $isControlPlane = $issuer === $controlPlane || $issuer === $controlPlane->value;

        return $isControlPlane && ($request->getAttribute('tier_signature_verified') === true
            || $request->getAttribute('internal_subrequest') === true);
    }

    private function checkLocalMenuPermission(PermissionContext $effective, string $action): bool
    {
        if ($this->permissionGuard === null && $this->profileRepo === null) {
            return false;
        }
        $g = $this->permissionGuard ?? new PermissionGuard(profileRepo: $this->profileRepo);

        return $action === 'view'
            ? ($g->canView($effective, 'system_menu') || $g->canView($effective, 'menu')
                || $g->canTool($effective, 'system_menu'))
            : ($g->canAction($effective, $action, 'system_menu') || $g->canAction($effective, $action, 'menu'));
    }
}
