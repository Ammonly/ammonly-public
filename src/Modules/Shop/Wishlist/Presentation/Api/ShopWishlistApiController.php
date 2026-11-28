<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Wishlist\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Wishlist\Application\DTO\ShopWishlistMergeRequestDto;
use App\Modules\Shop\Wishlist\Application\DTO\ShopWishlistToggleRequestDto;
use App\Modules\Shop\Wishlist\Application\Service\ShopWishlistService;
use App\Modules\Shop\Wishlist\Domain\Model\ShopWishlistItem;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Versioned REST API controller for customer wishlists (`/api/v1/shop/account/wishlist*`).
 *
 * Enforces customer authentication (`401` anonymous), strict BOLA customer scoping,
 * CSRF verification at the dispatcher layer, and centralized DTO validation (`422`).
 *
 * @package App\Modules\Shop\Wishlist\Presentation\Api
 */
final readonly class ShopWishlistApiController
{
    use ApiResponseTrait;

    private const string MSG_UNAUTHORIZED = 'Unauthorized. Please login.';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ShopWishlistService $wishlistService,
        private ShopCustomerSessionManager $sessionManager = new ShopCustomerSessionManager(),
        private ?SessionInterface $session = null,
        private RequestValidationService $validationService = new RequestValidationService(),
    ) {
    }

    /**
     * GET /api/v1/shop/account/wishlist
     */
    public function list(ServerRequestInterface $request): ResponseInterface
    {
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
        if ($customerId === null) {
            return $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401);
        }

        $query = $request->getQueryParams();
        $limit = min(100, max(1, (int) ($query['per_page'] ?? $query['limit'] ?? 50)));
        $page = max(1, (int) ($query['page'] ?? 1));
        $offset = isset($query['offset']) ? max(0, (int) $query['offset']) : (($page - 1) * $limit);

        $items = $this->wishlistService->listForCustomer($customerId, $limit, $offset);
        $productIds = $this->wishlistService->getProductIdsForCustomer($customerId);

        return $this->jsonSuccess($this->responseFactory, [
            'items'       => array_map(
                static fn(ShopWishlistItem $item): array => $item->toApiArray(),
                $items
            ),
            'product_ids' => $productIds,
            'count'       => count($productIds),
            'page'        => $page,
            'per_page'    => $limit,
        ], 200);
    }

    /**
     * POST /api/v1/shop/account/wishlist
     */
    public function toggle(ServerRequestInterface $request): ResponseInterface
    {
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
        if ($customerId === null) {
            return $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401);
        }

        $validated = $this->validationService->validateRequest($request, ShopWishlistToggleRequestDto::class);
        if (!$validated->isValid || !$validated->dto instanceof ShopWishlistToggleRequestDto) {
            return $this->jsonValidation($this->responseFactory, $validated->errors);
        }

        try {
            $result = $this->wishlistService->toggle(
                $customerId,
                $validated->dto->productId,
                $validated->dto->variantId
            );
            $response = $this->jsonSuccess($this->responseFactory, $result, 200);
        } catch (InvalidArgumentException $e) {
            $response = $this->jsonError($this->responseFactory, $e->getMessage(), 422);
        }

        return $response;
    }

    /**
     * POST /api/v1/shop/account/wishlist/merge
     */
    public function merge(ServerRequestInterface $request): ResponseInterface
    {
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
        if ($customerId === null) {
            return $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401);
        }

        $validated = $this->validationService->validateRequest($request, ShopWishlistMergeRequestDto::class);
        if (!$validated->isValid || !$validated->dto instanceof ShopWishlistMergeRequestDto) {
            return $this->jsonValidation($this->responseFactory, $validated->errors);
        }

        $result = $this->wishlistService->mergeGuestItems($customerId, $validated->dto->normalizedItems());

        return $this->jsonSuccess($this->responseFactory, $result, 200);
    }

    /**
     * DELETE /api/v1/shop/account/wishlist/{productId}
     */
    public function remove(ServerRequestInterface $request, int $productId): ResponseInterface
    {
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
        if ($customerId === null) {
            return $this->jsonError($this->responseFactory, self::MSG_UNAUTHORIZED, 401);
        }

        $variantId = $this->parseOptionalVariantQueryParam($request->getQueryParams());
        if ($productId <= 0 || $variantId === false) {
            $msg = $productId <= 0
                ? 'Valid positive productId is required.'
                : 'variant_id must be a non-negative integer.';
            return $this->jsonError($this->responseFactory, $msg, 422);
        }

        $result = $this->wishlistService->remove($customerId, $productId, $variantId);

        return $this->jsonSuccess($this->responseFactory, $result, 200);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function parseOptionalVariantQueryParam(array $query): int|null|false
    {
        if (!isset($query['variant_id']) || $query['variant_id'] === '') {
            return null;
        }
        if (!is_numeric($query['variant_id']) || (int) $query['variant_id'] < 0) {
            return false;
        }

        return (int) $query['variant_id'];
    }
}
