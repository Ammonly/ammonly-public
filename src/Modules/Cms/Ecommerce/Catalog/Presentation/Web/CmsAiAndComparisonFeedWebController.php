<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\Service\CategoryHierarchyRouter;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Tier\Policy\CmsViewAccessPolicy;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsIntegrationAvailabilityService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsAiCommerceFeedFormatter;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Category;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Product;
use App\Modules\Cms\Start\Pages\Application\Service\CmsPageService;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Web Controller serving Price-Comparison & Agentic AI Commerce Endpoints gated by `#80 Integrations`:
 * - `GET /shop/feeds/ceneo.xml` (`ceneo_feed` must be `active`)
 * - `GET /shop/llms.txt`, `GET /shop/p/{slug}.md`, `GET /shop/feeds/ai-products.jsonl` (`ai_commerce_feed` `active`)
 */
final readonly class CmsAiAndComparisonFeedWebController
{
    private const string MIME_MARKDOWN = 'text/markdown; charset=utf-8';
    private const string MIME_TEXT = 'text/plain; charset=utf-8';
    private const string ERR_FEED_DISABLED = 'Feed disabled.';

    public function __construct(
        private CmsCatalogService $catalogService,
        private CmsPageService $pageService,
        private ResponseFactoryInterface $responseFactory,
        private CmsAiCommerceFeedFormatter $formatter = new CmsAiCommerceFeedFormatter(),
        private CmsViewAccessPolicy $viewAccessPolicy = new CmsViewAccessPolicy(),
        private TrustedDomainService $trustedDomainService = new TrustedDomainService(),
        private ?CmsConfigService $configService = null,
        private string $activeProfile = '',
        private CmsIntegrationAvailabilityService $integrations = new CmsIntegrationAvailabilityService(),
        private ?CategoryHierarchyRouter $hierarchyRouter = null,
    ) {
    }

    public function ceneoFeed(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->integrations->isActive('ceneo_feed')) {
            return $this->textResponse(self::ERR_FEED_DISABLED, self::MIME_TEXT, 'noindex', 404);
        }
        [$baseUrl, $prefix, $products, $categories] = $this->loadPublicCatalog($request);
        $xml = $this->formatter->formatCeneoXml($products, $categories, $baseUrl, $prefix);

        return $this->textResponse($xml, 'application/xml; charset=utf-8', 'noindex');
    }

    public function llmsTxt(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->integrations->isActive('ai_commerce_feed')) {
            return $this->textResponse(self::ERR_FEED_DISABLED, self::MIME_TEXT, 'noindex', 404);
        }
        [$baseUrl, $prefix, $products, $categories] = $this->loadPublicCatalog($request);
        $guestCtx = ['is_authenticated' => false, 'user_id' => null];
        $allCategories = $this->catalogService->getAllCategories();
        $pages = array_values(array_filter(
            $this->pageService->filterAccessiblePages(
                $this->pageService->getNavigationPages(),
                $this->viewAccessPolicy,
                $guestCtx
            ),
            fn($p): bool => $this->catalogService->isCategoryIdAccessible(
                $p->categoryId,
                $allCategories,
                $this->viewAccessPolicy,
                $guestCtx
            )
        ));
        $storeName = $this->configService?->appName() ?: 'Ammonly Store';
        $canonicalPages = [];
        $canonicalCats = [];
        if ($this->hierarchyRouter !== null) {
            foreach ($pages as $pg) {
                $lang = $pg->languageCode !== '' ? $pg->languageCode : '*';
                $canonicalPages[$pg->id] = $this->hierarchyRouter->buildArticleUrl(
                    $pg, $allCategories, $lang, $prefix, $guestCtx
                );
            }
            foreach ($categories as $cat) {
                $cLang = $cat->languageCode !== '' ? $cat->languageCode : '*';
                $canonicalCats[$cat->id] = $this->hierarchyRouter->buildCategoryUrl(
                    $cat, $allCategories, $cLang, $prefix, 'catalog', $guestCtx
                );
            }
        }
        $md = $this->formatter->formatLlmsTxt(
            $products,
            $categories,
            $pages,
            $baseUrl,
            $prefix,
            $storeName,
            ['canonical_pages' => $canonicalPages, 'canonical_categories' => $canonicalCats]
        );

        return $this->textResponse($md, self::MIME_MARKDOWN, 'all');
    }

    public function productMarkdown(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        if (!$this->integrations->isActive('ai_commerce_feed')) {
            return $this->textResponse("# 404 Feed Disabled\n", self::MIME_MARKDOWN, 'noindex', 404);
        }
        $guestCtx = ['is_authenticated' => false, 'user_id' => null];
        $product = $this->catalogService->getProductBySlug($slug);
        $allCategories = $this->catalogService->getAllCategories();
        $accessible = $product !== null && $this->catalogService->isCategoryIdAccessible(
            $product->categoryId,
            $allCategories,
            $this->viewAccessPolicy,
            $guestCtx
        );
        if (!$accessible || $product === null) {
            return $this->textResponse("# 404 Product Not Found\n", self::MIME_MARKDOWN, 'noindex', 404);
        }

        $baseUrl = $this->resolveBaseUrl($request);
        $prefix = $this->resolvePathPrefix();
        $md = $this->formatter->formatProductMarkdown($product, $baseUrl, $prefix);

        return $this->textResponse($md, self::MIME_MARKDOWN, 'all');
    }

    public function aiProductsJsonl(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->integrations->isActive('ai_commerce_feed')) {
            return $this->textResponse(self::ERR_FEED_DISABLED, self::MIME_TEXT, 'noindex', 404);
        }
        [$baseUrl, $prefix, $products] = $this->loadPublicCatalog($request);
        $ndjson = $this->formatter->formatAiProductsJsonl($products, $baseUrl, $prefix);

        return $this->textResponse($ndjson, 'application/x-ndjson; charset=utf-8', 'noindex');
    }

    /**
     * @return array{0: string, 1: string, 2: list<Product>, 3: list<Category>}
     */
    private function loadPublicCatalog(ServerRequestInterface $request): array
    {
        $guestCtx = ['is_authenticated' => false, 'user_id' => null];
        $allCategories = $this->catalogService->getAllCategories();
        $visibleCategories = $this->catalogService->filterAccessibleCategories(
            $allCategories,
            $this->viewAccessPolicy,
            $guestCtx
        );
        $products = $this->catalogService->filterProductsByCategoryAccess(
            $this->catalogService->getActiveProducts(limit: 1000),
            $allCategories,
            $this->viewAccessPolicy,
            $guestCtx
        );

        return [$this->resolveBaseUrl($request), $this->resolvePathPrefix(), $products, $visibleCategories];
    }

    private function resolveBaseUrl(ServerRequestInterface $request): string
    {
        return \App\Modules\Cms\Start\Settings\Presentation\Service\CmsBaseUrlResolver::resolveBaseUrl(
            $request,
            $this->trustedDomainService
        );
    }

    private function resolvePathPrefix(): string
    {
        return \App\Modules\Cms\Start\Settings\Presentation\Service\CmsBaseUrlResolver::resolveShopPathPrefix(
            null,
            $this->activeProfile
        );
    }

    private function textResponse(
        string $body,
        string $contentType,
        string $robotsTag,
        int $status = 200
    ): ResponseInterface {
        $res = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', $contentType)
            ->withHeader('X-Robots-Tag', $robotsTag);
        $res->getBody()->write($body);

        return $res;
    }
}
