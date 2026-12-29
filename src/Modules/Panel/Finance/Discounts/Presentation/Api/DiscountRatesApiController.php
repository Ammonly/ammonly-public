<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Discounts\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Modules\Panel\Finance\Discounts\Application\DTO\DiscountRateDto;
use App\Modules\Panel\Finance\Discounts\Application\Service\DiscountApplicationService;
use App\Modules\Panel\Finance\Discounts\Domain\Model\DiscountRate;
use App\Shared\Infrastructure\Http\AbstractCrudApiController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API controller for managing discount rates (/api/v1/discounts).
 */
final readonly class DiscountRatesApiController extends AbstractCrudApiController
{
    private const string MODULE_NAME = 'discounts';

    public function __construct(
        private DiscountApplicationService $discountService,
        Psr17Factory $psr17Factory,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        parent::__construct($psr17Factory);
    }

    /** List all discount rates (GET /api/v1/discounts). */
    public function list(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $params = $request->getQueryParams();
        $filters = [];
        if (isset($params['is_active'])) {
            $filters['is_active'] = (int) $params['is_active'];
        }
        if (!empty($params['discount_type'])) {
            $filters['discount_type'] = (string) $params['discount_type'];
        }

        return $this->executeList(fn(): array => $this->discountService->getDiscounts($filters));
    }

    /** Get single discount rate (GET /api/v1/discounts/{id:\d+}). */
    public function detail(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request)) !== null) {
            return $denied;
        }

        $id = (int) ($request->getAttribute('id') ?? 0);
        return $this->executeDetail(
            $id,
            fn(int $targetId): ?DiscountRate => $this->discountService->getDiscount($targetId),
            'Discount rate not found.'
        );
    }

    /** Create new discount rate (POST /api/v1/discounts). */
    public function create(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'create', $ctx)) !== null) {
            return $denied;
        }
        $owner = $ctx !== null && $ctx->actorUserId > 0 ? $ctx->actorUserId : 1;

        return $this->executeValidatedCreate(
            $request,
            DiscountRateDto::class,
            fn(DiscountRateDto $dto): DiscountRate => $this->discountService->saveDiscount($dto, $owner)
        );
    }

    /** Update existing discount rate (PUT /api/v1/discounts/{id:\d+}). */
    public function update(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'edit', $ctx)) !== null) {
            return $denied;
        }
        $owner = $ctx !== null && $ctx->actorUserId > 0 ? $ctx->actorUserId : 1;

        $id = (int) ($request->getAttribute('id') ?? 0);
        return $this->executeUpdate(
            $request,
            $id,
            static fn(array $body, int $targetId): DiscountRateDto => DiscountRateDto::fromArray($body, $targetId),
            fn(DiscountRateDto $dto): DiscountRate => $this->discountService->saveDiscount($dto, $owner)
        );
    }

    /** Delete discount rate (DELETE /api/v1/discounts/{id:\d+}). */
    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorize($request, 'delete')) !== null) {
            return $denied;
        }

        $id = (int) ($request->getAttribute('id') ?? 0);
        return $this->handleDelete(
            $id,
            fn(int $targetId): bool => $this->discountService->deleteDiscount($targetId)
        );
    }

    private function authorize(
        ServerRequestInterface $request,
        ?string $action = null,
        ?PermissionContext &$resolvedCtx = null,
    ): ?ResponseInterface {
        $ctx = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE)
            ?? $request->getAttribute('permission_context');
        if (!$ctx instanceof PermissionContext || !$ctx->isAuthenticated()) {
            return $this->jsonError($this->psr17Factory, 'Authentication required.', 401);
        }
        $resolvedCtx = $ctx;
        $allowed = $this->permissionGuard !== null
            && $this->permissionGuard->canView($ctx, self::MODULE_NAME)
            && ($action === null || $this->permissionGuard->canAction($ctx, $action, self::MODULE_NAME));

        return $allowed ? null : $this->jsonError($this->psr17Factory, 'Forbidden: Insufficient permissions.', 403);
    }
}
