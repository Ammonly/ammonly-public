<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Menu\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Grid\GridRequest;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Menu\Application\Service\MenuManagementService;
use App\Modules\Menu\Application\Service\MenuManagementServiceInterface;
use App\Modules\Menu\Application\Service\MenuRecordsQueryService;
use App\Modules\Menu\Application\Service\MenuTreeBuilderInterface;
use App\Modules\Menu\Application\Service\MenuTreeBuilderService;
use App\Modules\Menu\Domain\Repository\MenuRepositoryInterface;
use App\Modules\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use PDO;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/** Menu Tree & Management REST API Controller. */
final readonly class MenuApiController
{
    use ApiResponseTrait;

    private const string CACHE_CONTROL_HEADER = 'private, max-age=300, must-revalidate';

    private ?MenuTreeBuilderInterface $customTreeBuilder;
    private MenuTreeBuilderInterface $treeBuilder;
    private MenuManagementServiceInterface $managementService;
    private MenuRecordsQueryService $recordsQueryService;
    private ?SessionInterface $session;
    private string $tablePrefix;
    private string $appProfile;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private MenuRepositoryInterface $menuRepository,
        private object $pdo,
        public TwigEnvironment $twig,
        ?string $tablePrefix = null,
        private ?MetadataRepositoryInterface $metadataRepo = null,
        private ?InstanceContextManagerInterface $instanceContextManager = null,
        ?string $appProfile = null,
        private ?ProfilePermissionRepositoryInterface $profileRepo = null,
        ?MenuTreeBuilderInterface $treeBuilder = null,
        ?MenuManagementServiceInterface $managementService = null,
        private ?PermissionGuard $permissionGuard = null,
        ?SessionInterface $session = null,
        ?MenuRecordsQueryService $recordsQueryService = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->appProfile = $appProfile ?? (new TierPrefixResolver())->resolveTier()->value;
        $this->session = $session ?? SecurityAndTemplateConfigurator::getActiveSession();
        $this->customTreeBuilder = $treeBuilder;
        $this->treeBuilder = $treeBuilder ?? new MenuTreeBuilderService(
            $this->menuRepository,
            $this->metadataRepo,
            $this->profileRepo,
            null,
            $this->session,
            $this->permissionGuard,
        );
        $pdoInstance = $this->pdo instanceof PDO ? $this->pdo : null;
        $this->managementService = $managementService ?? new MenuManagementService($this->pdo);
        $this->recordsQueryService = $recordsQueryService
            ?? new MenuRecordsQueryService($pdoInstance, $this->tablePrefix);
    }

    /** Handles /api/v1/menu/tree REST API request. */
    public function tree(?ServerRequestInterface $request = null): ResponseInterface
    {
        if (!$this->isTreeRequestAuthenticated($request)) {
            return $this->jsonError($this->responseFactory, 'Authentication required.', 401);
        }

        $effectiveProfile = ($this->instanceContextManager !== null && $this->instanceContextManager->isRemote())
            ? AppTier::crm()->value
            : $this->appProfile;

        $builder = $this->resolveTreeBuilder($request);
        $tree = $builder->buildMenuTree($effectiveProfile);
        $json = json_encode([
            'success' => true,
            'data'    => $tree,
            'tree'    => $tree,
        ], JSON_THROW_ON_ERROR);

        $etag = '"' . hash('sha256', $json) . '"';

        if ($request !== null && $request->getHeaderLine('If-None-Match') === $etag) {
            return $this->responseFactory->createResponse(304)
                ->withHeader('ETag', $etag)
                ->withHeader('Cache-Control', self::CACHE_CONTROL_HEADER);
        }

        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($json);

        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('ETag', $etag)
            ->withHeader('Cache-Control', self::CACHE_CONTROL_HEADER);
    }

    private function isTreeRequestAuthenticated(?ServerRequestInterface $request): bool
    {
        $reqCtx = $request?->getAttribute('permission_context');
        if ($reqCtx instanceof PermissionContext && $reqCtx->isAuthenticated()) {
            return true;
        }
        if ($this->session !== null && $this->session->has('user')) {
            $user = $this->session->get('user');

            return is_array($user) && ((int) ($user['id'] ?? 0) > 0);
        }

        return false;
    }

    private function resolveTreeBuilder(?ServerRequestInterface $request): MenuTreeBuilderInterface
    {
        if ($this->customTreeBuilder !== null || $request === null) {
            return $this->treeBuilder;
        }
        $reqCtx = $request->getAttribute('permission_context');
        if ($reqCtx instanceof PermissionContext && $reqCtx->isAuthenticated()) {
            return new MenuTreeBuilderService(
                menuRepository: $this->menuRepository,
                metadataRepo: $this->metadataRepo,
                profileRepo: $this->profileRepo,
                session: $this->session,
                permissionGuard: $this->permissionGuard,
                resolvedUser: [
                    'id' => $reqCtx->actorUserId,
                    'is_superuser' => $reqCtx->isSuperuser,
                    'profile_id' => $reqCtx->actorProfileId,
                ],
            );
        }

        return $this->treeBuilder;
    }

    public function records(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        $effective = $this->resolveEffectiveContext($ctx, $request);
        $denied = $this->authorizeMenu($effective, 'view', $request);
        if ($denied !== null) {
            return $denied;
        }

        $payload = $this->recordsQueryService->fetchRecords(
            GridRequest::fromRequest($request, 'sort_order'),
            $effective
        );
        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write((string) json_encode($payload, JSON_UNESCAPED_SLASHES));

        return $response->withHeader('Content-Type', 'application/json');
    }

    /** Handles GET /api/v1/menu/manage-tree REST API request. */
    public function manageTree(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        $effective = $this->resolveEffectiveContext($ctx, $request);
        $denied = $this->authorizeMenu($effective, 'view');
        if ($denied !== null) {
            return $denied;
        }

        $params = $request->getQueryParams();
        $tierId = isset($params['tier_id']) ? (int) $params['tier_id'] : 1;
        if ($tierId < 1 || AppTier::tryFromTierId($tierId) === null) {
            $tierId = 1;
        }
        if (!$this->isCrossTierAllowed($effective, $tierId)) {
            return $this->jsonError($this->responseFactory, 'Cross-tier menu access denied.', 403);
        }

        return $this->jsonSuccess($this->responseFactory, $this->managementService->getManageTree($tierId));
    }

    /** Handles POST /api/v1/menu/items REST API request. */
    public function createItem(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        $effective = $this->resolveEffectiveContext($ctx, $request);
        $denied = $this->authorizeMenu($effective, 'create');
        if ($denied !== null || $effective === null) {
            return $denied ?? $this->jsonError($this->responseFactory, 'Access denied.', 403);
        }

        $body = $this->extractBody($request);
        $targetTierId = (int) ($body['target_tier_id'] ?? $effective->actorTierId);
        if (!$this->isCrossTierAllowed($effective, $targetTierId)) {
            return $this->jsonError($this->responseFactory, 'Cross-tier menu mutation denied.', 403);
        }
        $body['created_by'] = $effective->actorUserId;
        $body['owner'] = $effective->actorUserId;

        return $this->executeMenuMutation(
            fn(): array => $this->managementService->createItem($body, $effective),
            'Invalid menu item request.',
            201
        );
    }

    /** Handles PUT /api/v1/menu/items/{id} REST API request. */
    public function updateItem(
        ServerRequestInterface $request,
        int $id,
        ?PermissionContext $ctx = null
    ): ResponseInterface {
        $effective = $this->resolveEffectiveContext($ctx, $request);
        $denied = $this->authorizeMenu($effective, 'edit');
        if ($denied !== null) {
            return $denied;
        }

        $body = $this->extractBody($request);
        if (isset($body['target_tier_id']) && !$this->isCrossTierAllowed($effective, (int) $body['target_tier_id'])) {
            return $this->jsonError($this->responseFactory, 'Cross-tier menu mutation denied.', 403);
        }

        return $this->executeMenuMutation(
            fn(): array => $this->managementService->updateItem($id, $body, $effective),
            'Invalid menu item update request.'
        );
    }

    /** Handles DELETE /api/v1/menu/items/{id} REST API request. */
    public function deleteItem(int $id, ?PermissionContext $ctx = null): ResponseInterface
    {
        $denied = $this->authorizeMenu($ctx, 'delete');
        if ($denied !== null) {
            return $denied;
        }

        try {
            $deleted = $this->managementService->deleteItem($id, $ctx);
        } catch (\InvalidArgumentException $e) {
            error_log('[MenuApiController::deleteItem] ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, 'Menu item deletion denied.', 403);
        }

        return $deleted
            ? $this->jsonSuccess($this->responseFactory, ['id' => $id, 'deleted' => true])
            : $this->jsonError($this->responseFactory, 'Item not found.', 404);
    }

    /** Handles POST /api/v1/menu/reorder REST API request. */
    public function reorder(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        $effective = $this->resolveEffectiveContext($ctx, $request);
        $denied = $this->authorizeMenu($effective, 'edit');
        if ($denied !== null) {
            return $denied;
        }

        $body = $this->extractBody($request);
        /** @var list<array{id: int, parent_id: int|null, sort_order: int}> $items */
        $items = isset($body['items']) && is_array($body['items']) ? $body['items'] : $body;

        return $this->executeMenuMutation(function () use ($items, $effective): array {
            $this->managementService->reorder($items, $effective);

            return ['reordered' => true];
        }, 'Invalid menu reorder request.');
    }

    /** Handles POST /api/v1/menu/items/{id}/move REST API request. */
    public function moveItem(
        ServerRequestInterface $request,
        int $id,
        ?PermissionContext $ctx = null
    ): ResponseInterface {
        $effective = $this->resolveEffectiveContext($ctx, $request);
        $denied = $this->authorizeMenu($effective, 'edit');
        if ($denied !== null) {
            return $denied;
        }

        $body = $this->extractBody($request);
        $direction = (string) ($body['direction'] ?? 'up');

        return $this->executeMenuMutation(
            fn(): array => $this->managementService->move($id, $direction, $effective),
            'Invalid menu move request.'
        );
    }

    /** @param callable(): array<string, mixed> $operation */
    private function executeMenuMutation(
        callable $operation,
        string $fallbackError,
        int $successStatus = 200
    ): ResponseInterface {
        try {
            return $this->jsonSuccess($this->responseFactory, $operation(), $successStatus);
        } catch (\InvalidArgumentException $e) {
            error_log('[MenuApiController::executeMenuMutation] ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, $fallbackError, 400);
        } catch (\Exception $e) {
            error_log($e->getMessage());

            return $this->jsonError($this->responseFactory, $fallbackError, 400);
        }
    }

    private function resolveEffectiveContext(
        ?PermissionContext $ctx,
        ?ServerRequestInterface $request = null
    ): ?PermissionContext {
        $reqCtx = $request?->getAttribute('permission_context');

        return $ctx ?? ($reqCtx instanceof PermissionContext ? $reqCtx : null);
    }

    private function isCrossTierAllowed(?PermissionContext $ctx, int $targetTierId): bool
    {
        $actorTier = $ctx !== null
            ? (AppTier::tryFromTierId($ctx->actorTierId) ?? AppTier::fromProfile($this->appProfile))
            : AppTier::fromProfile($this->appProfile);

        return $actorTier->isPanel() || $targetTierId === $actorTier->tierId();
    }

    private function authorizeMenu(
        ?PermissionContext $ctx,
        string $action,
        ?ServerRequestInterface $request = null
    ): ?ResponseInterface {
        $effective = $this->resolveEffectiveContext($ctx, $request);
        if ($effective === null || !$effective->isAuthenticated()) {
            return $this->jsonError($this->responseFactory, 'Authentication required.', 401);
        }
        if ($this->permissionGuard === null && $this->profileRepo === null) {
            return $this->jsonError($this->responseFactory, 'Access denied to menu management.', 403);
        }

        $guard = $this->permissionGuard ?? new PermissionGuard(profileRepo: $this->profileRepo);
        $allowed = $action === 'view'
            ? (
                $guard->canView($effective, 'system_menu')
                || $guard->canView($effective, 'menu')
                || $guard->canTool($effective, 'system_menu')
            )
            : (
                $guard->canAction($effective, $action, 'system_menu')
                || $guard->canAction($effective, $action, 'menu')
            );

        return $allowed ? null : $this->jsonError($this->responseFactory, 'Access denied to menu management.', 403);
    }

    /** @return array<string, mixed> */
    private function extractBody(ServerRequestInterface $request): array
    {
        return $this->parseJsonBody($request);
    }
}
