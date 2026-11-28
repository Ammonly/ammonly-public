<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Catalog\Domain\Model\Category;
use App\Modules\Shop\Catalog\Domain\Model\Product;
use App\Modules\Shop\Catalog\Domain\Model\ProductVariant;
use App\Modules\Shop\Catalog\Domain\Model\ShopService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * REST API controller serving public storefront catalog products, product detail by slug, and categories.
 *
 * @package App\Modules\Shop\Catalog\Presentation\Api
 */
final readonly class ShopCatalogApiController
{
    use ApiResponseTrait;

    private StorefrontViewAccessPolicy $viewAccessPolicy;

    public function __construct(
        private ShopCatalogService $catalogService,
        private ResponseFactoryInterface $responseFactory,
        ?StorefrontViewAccessPolicy $viewAccessPolicy = null,
        private ?ShopCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null
    ) {
        $this->viewAccessPolicy = $viewAccessPolicy ?? new StorefrontViewAccessPolicy();
    }

    /**
     * GET /api/v1/shop/products
     */
    public function listProducts(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($query['per_page'] ?? $query['limit'] ?? 24)));
        $filters = $this->extractCatalogFilters($query);

        $visitorCtx = $this->resolveVisitorContext($request);
        $allCategories = $this->catalogService->getAllCategories();
        if (
            $allCategories !== []
            && !empty($filters['category_id'])
            && !$this->catalogService->isCategoryIdAccessible(
                (int) $filters['category_id'],
                $allCategories,
                $this->viewAccessPolicy,
                $visitorCtx
            )
        ) {
            $catalogPage = ['products' => [], 'total' => 0, 'page' => $page, 'limit' => $perPage, 'pages' => 1];
        } else {
            if ($allCategories !== []) {
                $filters['accessible_category_ids'] = $this->catalogService->resolveAccessibleCategoryIds(
                    $allCategories,
                    $this->viewAccessPolicy,
                    $visitorCtx
                );
            }
            $catalogPage = $this->catalogService->getCatalogPage($filters, $page, $perPage);
        }
        $visibleProducts = $this->catalogService->filterProductsByCategoryAccess(
            $catalogPage['products'],
            $allCategories,
            $this->viewAccessPolicy,
            $visitorCtx
        );
        $visibleServices = $this->catalogService->filterServicesByCategoryAccess(
            $this->catalogService->getAllServices(24),
            $allCategories,
            $this->viewAccessPolicy,
            $visitorCtx
        );

        return $this->buildJsonResponse($this->responseFactory, [
            'success' => true,
            'data'    => [
                'products' => array_map(fn(Product $p): array => $this->serializeProduct($p, false), $visibleProducts),
                'services' => array_map(fn(ShopService $s): array => $this->serializeService($s), $visibleServices),
            ],
            'meta'    => [
                'page'        => $catalogPage['page'],
                'per_page'    => $catalogPage['limit'],
                'total_count' => $catalogPage['total'],
                'total_pages' => $catalogPage['pages'],
            ],
        ], 200);
    }

    /**
     * GET /api/v1/shop/products/{slug}
     */
    public function getProductBySlug(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $cleanSlug = trim(urldecode($slug));
        $product = $cleanSlug !== '' ? $this->catalogService->getProductBySlug($cleanSlug) : null;
        $visitorCtx = $this->resolveVisitorContext($request);
        $allCategories = $this->catalogService->getAllCategories();

        if (
            $product === null
            || !$product->isAvailableForSale()
            || !$this->catalogService->isCategoryIdAccessible(
                $product->categoryId,
                $allCategories,
                $this->viewAccessPolicy,
                $visitorCtx
            )
        ) {
            return $this->buildJsonResponse($this->responseFactory, [
                'success' => false,
                'error'   => ['code' => 'NOT_FOUND', 'message' => 'Product not found.'],
            ], 404);
        }

        return $this->buildJsonResponse($this->responseFactory, [
            'success' => true,
            'data'    => $this->serializeProduct($product, true),
        ], 200);
    }

    /**
     * GET /api/v1/shop/categories
     */
    public function listCategories(ServerRequestInterface $request): ResponseInterface
    {
        $visitorCtx = $this->resolveVisitorContext($request);
        $visible = $this->catalogService->filterAccessibleCategories(
            $this->catalogService->getAllCategories(),
            $this->viewAccessPolicy,
            $visitorCtx
        );

        return $this->buildJsonResponse($this->responseFactory, [
            'success' => true,
            'data'    => array_map(fn(Category $c): array => $this->serializeCategory($c), $visible),
        ], 200);
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function extractCatalogFilters(array $query): array
    {
        $filters = [];
        $q = trim((string) ($query['q'] ?? $query['query'] ?? ''));
        if ($q !== '') {
            $filters['query'] = mb_substr($q, 0, 128);
        }
        if (!empty($query['category_id'])) {
            $filters['category_id'] = (int) $query['category_id'];
        }
        if (!empty($query['supplier'])) {
            $filters['supplier'] = trim((string) $query['supplier']);
        }
        if (!empty($query['sort'])) {
            $filters['sort'] = trim((string) $query['sort']);
        }

        return $filters;
    }

    /** @return array{is_authenticated: bool, user_id: ?int} */
    private function resolveVisitorContext(ServerRequestInterface $request): array
    {
        $customerId = ($this->sessionManager ?? new ShopCustomerSessionManager())
            ->getAuthenticatedCustomerId($request, $this->session);

        return ['is_authenticated' => $customerId !== null, 'user_id' => $customerId];
    }

    /** @return array<string, mixed> */
    private function serializeProduct(Product $p, bool $includeFullDetails): array
    {
        $payload = [
            'id'                => $p->id,
            'name'              => $p->productName,
            'slug'              => $p->slug,
            'sku'               => $p->sku,
            'category_id'       => $p->categoryId,
            'supplier_name'     => $p->supplierName,
            'supplier_slug'     => $p->supplierSlug,
            'sales_price_net'   => $p->salesPriceNet,
            'sales_price_gross' => $p->salesPriceGross,
            'tax_rate'          => $p->taxRate,
            'currency'          => $p->currency,
            'unit'              => $p->unit,
            'is_available'      => $p->isAvailableForSale(),
            'thumbnail_url'     => $p->primaryImageUrl(),
            'short_description' => $p->shortDescription,
        ];
        if ($includeFullDetails) {
            $payload['barcode'] = $p->barcode;
            $payload['full_description'] = $p->fullDescription;
            $payload['images'] = $p->images;
            $payload['variants'] = array_map(static fn(ProductVariant $v): array => [
                'id'                   => $v->id,
                'sku'                  => $v->variantSku,
                'name'                 => $v->variantName,
                'attributes'           => $v->attributes,
                'price_override_gross' => $v->priceOverrideGross,
                'price_override_net'   => $v->priceOverrideNet,
                'is_available'         => $v->isInStock(),
            ], $p->variants);
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    private function serializeService(ShopService $s): array
    {
        return [
            'id'                => $s->id,
            'name'              => $s->serviceName,
            'slug'              => $s->slug,
            'sku'               => $s->sku,
            'category_id'       => $s->categoryId,
            'sales_price_net'   => $s->salesPriceNet,
            'sales_price_gross' => $s->salesPriceGross,
            'tax_rate'          => $s->taxRate,
            'currency'          => $s->currency,
            'unit'              => $s->unit,
            'is_available'      => $s->isAvailableForSale(),
            'short_description' => $s->shortDescription,
        ];
    }

    /** @return array<string, mixed> */
    private function serializeCategory(Category $c): array
    {
        return [
            'id'             => $c->id,
            'name'           => $c->categoryName,
            'slug'           => $c->slug,
            'parent_id'      => $c->parentId,
            'products_count' => $c->productsCount,
            'services_count' => $c->servicesCount,
            'children'       => array_map(fn(Category $child): array => $this->serializeCategory($child), $c->children),
        ];
    }
}
