<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Policy\CmsViewAccessPolicy;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\CatalogEntityTranslation;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Category;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Product;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\ProductVariant;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\CmsService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Yiisoft\Session\SessionInterface;

/**
 * REST API controller serving public storefront catalog products, services, detail by slug, and categories.
 */
final readonly class CmsCatalogApiController
{
    use ApiResponseTrait;

    private CmsViewAccessPolicy $viewAccessPolicy;

    public function __construct(
        private CmsCatalogService $catalogService,
        private ResponseFactoryInterface $responseFactory,
        ?CmsViewAccessPolicy $viewAccessPolicy = null,
        private ?CmsCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null
    ) {
        $this->viewAccessPolicy = $viewAccessPolicy ?? new CmsViewAccessPolicy();
    }

    /** GET /api/v1/cms/products */
    public function listProducts(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($query['per_page'] ?? $query['limit'] ?? 24)));
        $filters = $this->extractCatalogFilters($query);
        $lang = trim((string) ($query['lang'] ?? ''));

        $visitorCtx = $this->resolveVisitorContext($request);
        $allCategories = $this->catalogService->getAllCategories();
        if (
            $allCategories !== [] && !empty($filters['category_id'])
            && !$this->catalogService->isCategoryIdAccessible(
                (int) $filters['category_id'], $allCategories, $this->viewAccessPolicy, $visitorCtx
            )
        ) {
            $catalogPage = ['products' => [], 'total' => 0, 'page' => $page, 'limit' => $perPage, 'pages' => 1];
        } else {
            if ($allCategories !== []) {
                $filters['accessible_category_ids'] = $this->catalogService->resolveAccessibleCategoryIds(
                    $allCategories, $this->viewAccessPolicy, $visitorCtx
                );
            }
            $catalogPage = $this->catalogService->getCatalogPage($filters, $page, $perPage);
        }
        $visibleProducts = $this->catalogService->filterProductsByCategoryAccess(
            $catalogPage['products'], $allCategories, $this->viewAccessPolicy, $visitorCtx
        );
        $visibleServices = $this->catalogService->filterServicesByCategoryAccess(
            $this->catalogService->getAllServices(24), $allCategories, $this->viewAccessPolicy, $visitorCtx
        );
        if ($lang !== '' && $lang !== '*' && $this->catalogService->translations() !== null) {
            $visibleServices = $this->catalogService->translations()->overlayServices($visibleServices, $lang);
        }

        return $this->buildJsonResponse($this->responseFactory, [
            'success' => true,
            'data'    => [
                'products' => array_map(fn(Product $p): array => $this->serializeProduct($p, false), $visibleProducts),
                'services' => array_map(fn(CmsService $s): array => $this->serializeService($s), $visibleServices),
            ],
            'meta'    => [
                'page'        => $catalogPage['page'],
                'per_page'    => $catalogPage['limit'],
                'total_count' => $catalogPage['total'],
                'total_pages' => $catalogPage['pages'],
            ],
        ], 200);
    }

    /** GET /api/v1/cms/products/{slug} */
    public function getProductBySlug(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $cleanSlug = trim(urldecode($slug));
        $lang = trim((string) ($request->getQueryParams()['lang'] ?? '*'));
        $trSvc = $this->catalogService->translations();
        $bundle = ($cleanSlug !== '' && $trSvc !== null)
            ? $trSvc->resolveProductByIdentifier($this->catalogService, $cleanSlug, $lang)
            : null;
        $product = $bundle !== null ? $bundle['product'] : $this->findDirectProduct($cleanSlug);
        $visitorCtx = $this->resolveVisitorContext($request);
        $allCategories = $this->catalogService->getAllCategories();

        if (
            $product === null || !$product->isAvailableForSale()
            || !$this->catalogService->isCategoryIdAccessible(
                $product->categoryId, $allCategories, $this->viewAccessPolicy, $visitorCtx
            )
        ) {
            return $this->buildJsonResponse($this->responseFactory, [
                'success' => false,
                'error'   => ['code' => 'NOT_FOUND', 'message' => 'Product not found.'],
            ], 404);
        }
        $data = $this->serializeProduct($product, true);
        if ($bundle !== null && $bundle['translations'] !== []) {
            $data['alternates'] = $this->serializeAlternates($bundle['translations'], '/cms/p/');
        }

        return $this->buildJsonResponse($this->responseFactory, ['success' => true, 'data' => $data], 200);
    }

    /** GET /api/v1/cms/services/{slug} */
    public function getServiceBySlug(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $cleanSlug = trim(urldecode($slug));
        $lang = trim((string) ($request->getQueryParams()['lang'] ?? '*'));
        $trSvc = $this->catalogService->translations();
        $bundle = ($cleanSlug !== '' && $trSvc !== null)
            ? $trSvc->resolveServiceByIdentifier($this->catalogService, $cleanSlug, $lang)
            : null;
        $service = $bundle !== null ? $bundle['service'] : $this->findDirectService($cleanSlug);
        $visitorCtx = $this->resolveVisitorContext($request);
        $allCategories = $this->catalogService->getAllCategories();

        if (
            $service === null || !$service->isAvailableForSale()
            || !$this->catalogService->isCategoryIdAccessible(
                $service->categoryId, $allCategories, $this->viewAccessPolicy, $visitorCtx
            )
        ) {
            return $this->buildJsonResponse($this->responseFactory, [
                'success' => false,
                'error'   => ['code' => 'NOT_FOUND', 'message' => 'Service not found.'],
            ], 404);
        }
        $data = $this->serializeService($service, true);
        if ($bundle !== null && $bundle['translations'] !== []) {
            $data['alternates'] = $this->serializeAlternates($bundle['translations'], '/cms/service/');
        }

        return $this->buildJsonResponse($this->responseFactory, ['success' => true, 'data' => $data], 200);
    }

    /** GET /api/v1/cms/categories */
    public function listCategories(ServerRequestInterface $request): ResponseInterface
    {
        $visitorCtx = $this->resolveVisitorContext($request);
        $visible = $this->catalogService->filterAccessibleCategories(
            $this->catalogService->getAllCategories(), $this->viewAccessPolicy, $visitorCtx
        );

        return $this->buildJsonResponse($this->responseFactory, [
            'success' => true,
            'data'    => array_map(fn(Category $c): array => $this->serializeCategory($c), $visible),
        ], 200);
    }

    /** @param array<string, mixed> $query @return array<string, mixed> */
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
        $lang = strtolower(trim((string) ($query['lang'] ?? '')));
        if ($lang !== '' && $lang !== '*' && preg_match('/^[a-z]{2,5}(?:-[a-z]{2,4})?$/', $lang) === 1) {
            $filters['lang'] = $lang;
        }

        return $filters;
    }

    private function findDirectProduct(string $cleanSlug): ?Product
    {
        return $cleanSlug !== '' ? $this->catalogService->getProductBySlug($cleanSlug) : null;
    }

    private function findDirectService(string $cleanSlug): ?CmsService
    {
        return $cleanSlug !== '' ? $this->catalogService->getServiceBySlug($cleanSlug) : null;
    }

    /** @return array{is_authenticated: bool, user_id: ?int} */
    private function resolveVisitorContext(ServerRequestInterface $request): array
    {
        $customerId = ($this->sessionManager ?? new CmsCustomerSessionManager())
            ->getAuthenticatedCustomerId($request, $this->session);

        return ['is_authenticated' => $customerId !== null, 'user_id' => $customerId];
    }

    /** @return array<string, mixed> */
    private function serializeProduct(Product $p, bool $includeFullDetails): array
    {
        $payload = [
            'id' => $p->id, 'name' => $p->productName, 'slug' => $p->slug, 'sku' => $p->sku,
            'language_code' => $p->languageCode, 'category_id' => $p->categoryId,
            'supplier_name' => $p->supplierName, 'supplier_slug' => $p->supplierSlug,
            'sales_price_net' => $p->salesPriceNet, 'sales_price_gross' => $p->salesPriceGross,
            'tax_rate' => $p->taxRate, 'currency' => $p->currency, 'unit' => $p->unit,
            'is_available' => $p->isAvailableForSale(), 'thumbnail_url' => $p->primaryImageUrl(),
            'short_description' => $p->shortDescription,
        ];
        if ($includeFullDetails) {
            $payload += [
                'barcode' => $p->barcode, 'full_description' => $p->fullDescription,
                'meta_title' => $p->metaTitle, 'meta_description' => $p->metaDescription, 'images' => $p->images,
                'variants' => array_map(static fn(ProductVariant $v): array => [
                    'id' => $v->id, 'sku' => $v->variantSku, 'name' => $v->variantName,
                    'attributes' => $v->attributes, 'price_override_gross' => $v->priceOverrideGross,
                    'price_override_net' => $v->priceOverrideNet, 'is_available' => $v->isInStock(),
                ], $p->variants),
            ];
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    private function serializeService(CmsService $s, bool $includeFullDetails = false): array
    {
        $payload = [
            'id' => $s->id, 'name' => $s->serviceName, 'slug' => $s->slug, 'sku' => $s->sku,
            'language_code' => $s->languageCode, 'category_id' => $s->categoryId,
            'sales_price_net' => $s->salesPriceNet, 'sales_price_gross' => $s->salesPriceGross,
            'tax_rate' => $s->taxRate, 'currency' => $s->currency, 'unit' => $s->unit,
            'is_available' => $s->isAvailableForSale(), 'short_description' => $s->shortDescription,
        ];
        if ($includeFullDetails) {
            $payload += [
                'full_description' => $s->fullDescription,
                'meta_title' => $s->metaTitle, 'meta_description' => $s->metaDescription,
            ];
        }

        return $payload;
    }

    /**
     * @param array<string, CatalogEntityTranslation> $translations
     * @return array<string, array{slug: string, url: string}>
     */
    private function serializeAlternates(array $translations, string $urlPrefix): array
    {
        $out = [];
        foreach ($translations as $lang => $tr) {
            $out[$lang] = ['slug' => $tr->slug, 'url' => $urlPrefix . rawurlencode($tr->slug)];
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private function serializeCategory(Category $c): array
    {
        return [
            'id'                   => $c->id,
            'name'                 => $c->categoryName,
            'slug'                 => $c->slug,
            'parent_id'            => $c->parentId,
            'icon_class'           => $c->iconClass,
            'intro'                => $c->intro,
            'description'          => $c->description,
            'description_position' => $c->descriptionPosition,
            'products_count'       => $c->productsCount,
            'services_count'       => $c->servicesCount,
            'children'             => array_map(fn(Category $ch): array => $this->serializeCategory($ch), $c->children),
        ];
    }
}
