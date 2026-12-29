<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\GridRequest;
use App\Core\Instance\Domain\Exception\RemoteInstanceApiException;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\System\Menu\Application\DTO\MenuItemMutationDto;
use App\Modules\Panel\System\Menu\Application\DTO\MenuMoveRequestDto;
use App\Modules\Panel\System\Menu\Application\DTO\MenuReorderRequestDto;
use App\Modules\Panel\System\Menu\Application\Service\MenuPresentationApplicationService;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/** Menu Tree & Management REST API Controller. */
final readonly class MenuApiController
{
    use ApiResponseTrait;

    private const string CACHE_CONTROL_HEADER = 'private, max-age=300, must-revalidate';
    private const string ERR_CROSS_TIER_MUTATION = 'Cross-tier menu mutation denied.';

    private MenuPresentationApplicationService $runtime;
    private RequestValidationService $validator;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        object $menuRepository,
        object $pdo,
        public TwigEnvironment $twig,
        ?string $tablePrefix = null,
        ?object $metadataRepo = null,
        mixed ...$options,
    ) {
        $this->runtime = MenuPresentationApplicationService::fromSources(
            $menuRepository,
            $pdo,
            $tablePrefix,
            $metadataRepo,
            $options
        );
        $val = $options['validator'] ?? null;
        $this->validator = $val instanceof RequestValidationService ? $val : new RequestValidationService();
    }

    /** Handles `/api/v1/menu/tree` REST API request. */
    public function tree(?ServerRequestInterface $request = null): ResponseInterface
    {
        if (!$this->isTreeRequestAuthenticated($request)) {
            return $this->jsonError($this->responseFactory, 'Authentication required.', 401);
        }
        $tree = $this->runtime->buildMenuTreeForRequest($request);
        $responder = new ApiJsonResponder($this->responseFactory);
        $json = (string) $responder->payload([
            'success' => true, 'status' => true, 'data' => $tree, 'tree' => $tree,
        ])->getBody();

        return $responder->cached($json, $request, self::CACHE_CONTROL_HEADER);
    }

    public function records(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        $auth = $this->authorizeAndResolve($ctx, 'view', $request);
        if ($auth instanceof ResponseInterface) {
            return $auth;
        }
        $payload = $this->runtime->fetchRecords(GridRequest::fromRequest($request, 'sort_order'), $auth);

        return (new ApiJsonResponder($this->responseFactory))->payload($payload);
    }

    public function manageTree(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        $effective = $this->authorizeAndResolve($ctx, 'view', $request);
        if ($effective instanceof ResponseInterface) {
            return $effective;
        }
        $params = $request->getQueryParams();
        $rawTier = isset($params['tier_id'])
            ? (int) $params['tier_id']
            : $this->runtime->crossTierProxy->resolveTargetTierId($request, [], $this->runtime->localTierId);
        $tierId = ($rawTier >= 1 && AppTier::tryFromTierId($rawTier) !== null) ? $rawTier : 1;
        if (!$this->isCrossTierAllowed($effective, $tierId)) {
            return $this->jsonError($this->responseFactory, 'Cross-tier menu access denied.', 403);
        }

        return $this->executeMenuMutation(
            fn(): array => $this->runtime->crossTierProxy->manageTree($tierId, $effective)
                ?? $this->runtime->managementService->getManageTree($tierId),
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
        $targetTierId = $this->runtime->crossTierProxy->resolveTargetTierId($request, $body, $effective->actorTierId);
        if (!$this->isCrossTierAllowed($effective, $targetTierId)) {
            return $this->jsonError($this->responseFactory, self::ERR_CROSS_TIER_MUTATION, 403);
        }
        [$body['target_tier_id'], $body['created_by'], $body['owner']] = [
            $targetTierId, $effective->actorUserId, $effective->actorUserId,
        ];

        return $this->executeMenuMutation(
            fn(): array => $this->runtime->crossTierProxy->createItem($targetTierId, $body, $effective)
                ?? $this->runtime->managementService->createItem($body, $effective),
            'Invalid menu item request.',
            201
        );
    }

    public function updateItem(
        ServerRequestInterface $request,
        int $id,
        ?PermissionContext $ctx = null,
    ): ResponseInterface {
        $prepared = $this->prepareValidatedMutation($request, $ctx, 'edit', MenuItemMutationDto::class);
        if ($prepared instanceof ResponseInterface) {
            return $prepared;
        }
        [$effective, $dto, $sanitized] = $prepared;
        $body = $dto->filterProvidedPayload($sanitized);
        $targetTierId = $this->runtime->crossTierProxy->resolveTargetTierId(
            $request,
            $body,
            $this->runtime->localTierId
        );
        if (!$this->isCrossTierAllowed($effective, $targetTierId)) {
            return $this->jsonError($this->responseFactory, self::ERR_CROSS_TIER_MUTATION, 403);
        }

        return $this->executeMenuMutation(
            fn(): array => $this->runtime->crossTierProxy->updateItem($id, $targetTierId, $body, $effective)
                ?? $this->runtime->managementService->updateItem($id, $body, $effective),
            'Invalid menu item update request.'
        );
    }

    public function deleteItem(
        int $id,
        ?PermissionContext $ctx = null,
        ?ServerRequestInterface $request = null,
    ): ResponseInterface {
        $effective = $this->authorizeAndResolve($ctx, 'delete', $request);
        if ($effective instanceof ResponseInterface) {
            return $effective;
        }
        $targetTierId = $this->runtime->crossTierProxy->resolveTargetTierId($request, [], $this->runtime->localTierId);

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
            ? ['target_tier_id' => $items[0]['target_tier_id']]
            : $sanitized;
        $targetTierId = $this->runtime->crossTierProxy->resolveTargetTierId(
            $request,
            $firstTier,
            $this->runtime->localTierId
        );
        if (!$this->isCrossTierAllowed($effective, $targetTierId)) {
            return $this->jsonError($this->responseFactory, self::ERR_CROSS_TIER_MUTATION, 403);
        }

        return $this->executeMenuMutation(
            fn(): array => $this->runtime->crossTierProxy->reorder($targetTierId, $items, $effective)
                ?? ['reordered' => $this->runtime->managementService->reorder($items, $effective)],
            'Invalid menu reorder request.'
        );
    }

    public function moveItem(
        ServerRequestInterface $request,
        int $id,
        ?PermissionContext $ctx = null,
    ): ResponseInterface {
        $prepared = $this->prepareValidatedMutation($request, $ctx, 'edit', MenuMoveRequestDto::class);
        if ($prepared instanceof ResponseInterface) {
            return $prepared;
        }
        [$effective, $dto, $sanitized] = $prepared;
        $targetTierId = $this->runtime->crossTierProxy->resolveTargetTierId(
            $request,
            $sanitized,
            $this->runtime->localTierId
        );
        if (!$this->isCrossTierAllowed($effective, $targetTierId)) {
            return $this->jsonError($this->responseFactory, self::ERR_CROSS_TIER_MUTATION, 403);
        }

        return $this->executeMenuMutation(
            fn(): array => $this->runtime->crossTierProxy->moveItem($id, $targetTierId, $dto->direction, $effective)
                ?? $this->runtime->managementService->move($id, $dto->direction, $effective),
            'Invalid menu move request.'
        );
    }

    private function executeDeleteOperation(int $id, int $targetTierId, PermissionContext $ctx): ResponseInterface
    {
        try {
            $deleted = $this->runtime->crossTierProxy->deleteItem($id, $targetTierId, $ctx)
                ?? $this->runtime->managementService->deleteItem($id, $ctx);
            $response = $deleted
                ? $this->jsonSuccess($this->responseFactory, ['id' => $id, 'deleted' => true])
                : $this->jsonError($this->responseFactory, 'Item not found.', 404);
        } catch (InvalidArgumentException $e) {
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
        ServerRequestInterface $req,
        ?PermissionContext $ctx,
        string $action,
        string $dtoClass,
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
        } catch (Exception $e) {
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
        $sess = $this->runtime->session;
        $user = ($sess !== null && $sess->has('user')) ? $sess->get('user') : null;

        return is_array($user) && ((int) ($user['id'] ?? 0) > 0);
    }

    private function isCrossTierAllowed(?PermissionContext $ctx, int $targetTierId): bool
    {
        $actorTier = $ctx !== null
            ? (AppTier::tryFromTierId($ctx->actorTierId) ?? AppTier::fromProfile($this->runtime->appProfile))
            : AppTier::fromProfile($this->runtime->appProfile);

        return $actorTier->supportsMultiTierManagement() || $targetTierId === $actorTier->tierId();
    }

    private function authorizeAndResolve(
        ?PermissionContext $ctx,
        string $action,
        ?ServerRequestInterface $request = null,
    ): PermissionContext|ResponseInterface {
        $reqCtx = $request?->getAttribute('permission_context');
        $effective = $ctx ?? ($reqCtx instanceof PermissionContext ? $reqCtx : null);
        if ($effective === null || !$effective->isAuthenticated()) {
            return $this->jsonError($this->responseFactory, 'Authentication required.', 401);
        }
        if (
            $this->isVerifiedWorkloadPanelS2S($request)
            || $this->runtime->hasLocalMenuPermission($effective, $action)
        ) {
            return $effective;
        }

        return $this->jsonError($this->responseFactory, 'Access denied to menu management.', 403);
    }

    private function isVerifiedWorkloadPanelS2S(?ServerRequestInterface $request): bool
    {
        if ($request === null || AppTier::fromProfile($this->runtime->appProfile)->isControlPlane()) {
            return false;
        }
        $issuer = $request->getAttribute('issuer_tier');
        $controlPlane = AppTier::controlPlane();
        $isControlPlane = $issuer === $controlPlane || $issuer === $controlPlane->value;

        return $isControlPlane && ($request->getAttribute('tier_signature_verified') === true
            || $request->getAttribute('internal_subrequest') === true);
    }
}
