<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Catalog\Application\Service\ShopAiCommerceFeedFormatter;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Pages\Application\Service\ShopPageService;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Web Controller serving Price-Comparison & Agentic AI Commerce Endpoints:
 * - `GET /shop/feeds/ceneo.xml` (streaming `XMLWriter` Ceneo offer feed)
 * - `GET /shop/llms.txt` (AI Assistant Storefront Discovery Index)
 * - `GET /shop/p/{slug}.md` (Markdown Product Specification Card)
 * - `GET /shop/feeds/ai-products.jsonl` (OpenAI / Agentic Commerce NDJSON feed)
 */
final readonly class ShopAiAndComparisonFeedWebController
{
    private const string MIME_MARKDOWN = 'text/markdown; charset=utf-8';

    public function __construct(
        private ShopCatalogService $catalogService,
        private ShopPageService $pageService,
        private ResponseFactoryInterface $responseFactory,
        private ShopAiCommerceFeedFormatter $formatter = new ShopAiCommerceFeedFormatter(),
        private StorefrontViewAccessPolicy $viewAccessPolicy = new StorefrontViewAccessPolicy(),
        private TrustedDomainService $trustedDomainService = new TrustedDomainService(),
        private ?StorefrontConfigService $configService = null,
        private string $activeProfile = ''
    ) {
    }

    public function ceneoFeed(ServerRequestInterface $request): ResponseInterface
    {
        [$baseUrl, $prefix, $products, $categories] = $this->loadPublicCatalog($request);
        $xml = $this->formatter->formatCeneoXml($products, $categories, $baseUrl, $prefix);

        return $this->textResponse($xml, 'application/xml; charset=utf-8', 'noindex');
    }

    public function llmsTxt(ServerRequestInterface $request): ResponseInterface
    {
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
        $md = $this->formatter->formatLlmsTxt($products, $categories, $pages, $baseUrl, $prefix, $storeName);

        return $this->textResponse($md, self::MIME_MARKDOWN, 'all');
    }

    public function productMarkdown(ServerRequestInterface $request, string $slug): ResponseInterface
    {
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
        [$baseUrl, $prefix, $products] = $this->loadPublicCatalog($request);
        $ndjson = $this->formatter->formatAiProductsJsonl($products, $baseUrl, $prefix);

        return $this->textResponse($ndjson, 'application/x-ndjson; charset=utf-8', 'noindex');
    }

    /**
     * @return array{
     *   0: string,
     *   1: string,
     *   2: list<\App\Modules\Shop\Catalog\Domain\Model\Product>,
     *   3: list<\App\Modules\Shop\Catalog\Domain\Model\Category>
     * }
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
        $uri = $request->getUri();
        $rawHost = $request->getHeaderLine('Host') ?: $uri->getHost();
        $cleanHost = strtolower(trim(explode(':', $rawHost)[0]));
        $trusted = $cleanHost !== ''
            && preg_match('/^[a-z0-9.-]+$/i', $cleanHost) === 1
            && $this->trustedDomainService->isHostTrusted($rawHost);
        if (!$trusted) {
            $envUrl = (string) (getenv('APP_URL') ?: ($_ENV['APP_URL'] ?? ''));
            return $envUrl !== '' ? rtrim($envUrl, '/') : 'https://localhost';
        }
        $scheme = \App\Core\Security\Http\ClientIpResolver::isHttps($request) ? 'https' : 'http';

        return "{$scheme}://{$cleanHost}";
    }

    private function resolvePathPrefix(): string
    {
        $isShop = $this->activeProfile === 'shop'
            || (defined('AMMONLY_APP_PROFILE') && constant('AMMONLY_APP_PROFILE') === 'shop');

        return $isShop ? '' : '/shop';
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
