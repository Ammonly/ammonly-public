<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\Service\CategoryHierarchyRouter;
use App\Core\Cms\Application\Service\CmsRichMediaParser;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Core\Seo\Application\Service\SitemapAndRobotsBuilder;
use App\Core\Tier\Application\Service\TierSearchIndexingPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Application\Service\StorefrontIntegrationAvailabilityService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Catalog\Application\Service\ShopSitemapEntriesCollector;
use App\Modules\Shop\Catalog\Domain\Model\Product;
use App\Modules\Shop\Catalog\Domain\Model\ProductVariant;
use App\Modules\Shop\Catalog\Domain\Model\ShopService;
use App\Modules\Shop\Pages\Application\Service\ShopPageService;
use App\Modules\Shop\Presentation\Service\StorefrontWebContextHelper;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use XMLWriter;
use Yiisoft\Translator\TranslatorInterface;

/** Web controller serving storefront SEO artifacts: robots.txt, sitemap.xml, and Google GMC feed. */
final readonly class ShopSeoWebController
{
    private const string GOOGLE_FEED_NS = 'https://base.google.com/ns/1.0';
    private const string TEXT_PLAIN_UTF8 = 'text/plain; charset=utf-8';
    private const string TAG_PRICE = 'g:price';
    private const string TAG_TITLE = 'g:title';
    private const string TAG_DESC = 'g:description';
    private const string TAG_LINK = 'g:link';
    private const string TAG_IMAGE = 'g:image_link';
    private const string TAG_CONDITION = 'g:condition';
    private const string TAG_AVAILABILITY = 'g:availability';
    private const string TAG_BRAND = 'g:brand';
    private const string TAG_GPC = 'g:google_product_category';
    private StorefrontViewAccessPolicy $viewAccessPolicy;
    private SitemapAndRobotsBuilder $seoArtifactsBuilder;
    private ShopSitemapEntriesCollector $entriesCollector;

    public function __construct(
        private ShopCatalogService $catalogService,
        ShopPageService $pageService,
        private ResponseFactoryInterface $responseFactory,
        private string $activeProfile = '',
        private TrustedDomainService $trustedDomainService = new TrustedDomainService(),
        ?StorefrontViewAccessPolicy $viewAccessPolicy = null,
        private ?StorefrontConfigService $configService = null,
        private ?TranslatorInterface $translator = null,
        private StorefrontIntegrationAvailabilityService $integrations = new StorefrontIntegrationAvailabilityService(),
        private ?TierSearchIndexingPolicy $indexingPolicy = null,
        ?CategoryHierarchyRouter $hierarchyRouter = null,
        ?CmsRichMediaParser $richMediaParser = null,
    ) {
        $this->viewAccessPolicy = $viewAccessPolicy ?? new StorefrontViewAccessPolicy();
        $this->seoArtifactsBuilder = new SitemapAndRobotsBuilder();
        $this->entriesCollector = new ShopSitemapEntriesCollector(
            $catalogService,
            $pageService,
            $this->viewAccessPolicy,
            $integrations,
            $hierarchyRouter,
            $richMediaParser
        );
    }

    public function robots(ServerRequestInterface $request): ResponseInterface
    {
        $indexable = $this->isStorefrontIndexable();
        $prefix = $this->resolvePathPrefix();
        $content = $this->seoArtifactsBuilder->buildRobotsTxt(
            $this->resolveBaseUrl($request),
            $prefix,
            $indexable,
            $this->entriesCollector->resolveAllowPaths($prefix),
            $this->entriesCollector->resolveDisallowPaths($prefix),
            'Ammonly Storefront'
        );
        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($content);

        return $response
            ->withHeader('Content-Type', self::TEXT_PLAIN_UTF8)
            ->withHeader('X-Robots-Tag', $indexable ? 'all' : TierSearchIndexingPolicy::NOINDEX_DIRECTIVE);
    }

    public function sitemap(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isStorefrontIndexable()) {
            $disabled = $this->responseFactory->createResponse(404);
            $disabled->getBody()->write('Sitemap disabled because search engine indexing is turned off for this tier.');
            return $disabled
                ->withHeader('Content-Type', self::TEXT_PLAIN_UTF8)
                ->withHeader('X-Robots-Tag', TierSearchIndexingPolicy::NOINDEX_DIRECTIVE);
        }

        $xml = $this->seoArtifactsBuilder->buildSitemapXml(
            $this->resolveBaseUrl($request),
            $this->entriesCollector->collectEntries($this->resolvePathPrefix())
        );
        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($xml);

        return $response
            ->withHeader('Content-Type', 'application/xml; charset=utf-8')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** Generates Editorial Blog RSS 2.0 XML feed (`/shop/blog/rss.xml`) when storefront indexing is enabled. */
    public function blogFeed(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isStorefrontIndexable()) {
            $disabled = $this->responseFactory->createResponse(404);
            $disabled->getBody()->write('Blog RSS feed disabled because search engine indexing is turned off.');

            return $disabled
                ->withHeader('Content-Type', self::TEXT_PLAIN_UTF8)
                ->withHeader('X-Robots-Tag', TierSearchIndexingPolicy::NOINDEX_DIRECTIVE);
        }

        $baseUrl = $this->resolveBaseUrl($request);
        $prefix = $this->resolvePathPrefix();
        $siteTitle = $this->configService !== null && $this->configService->companyName() !== ''
            ? $this->configService->companyName() . ' — Blog'
            : 'Ammonly Editorial Blog';
        $xml = $this->seoArtifactsBuilder->buildBlogRssXml(
            $baseUrl,
            "{$prefix}/blog/rss.xml",
            $siteTitle,
            'Latest articles, guides, and editorial announcements',
            $this->entriesCollector->collectBlogRssItems($prefix, 30)
        );
        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($xml);

        return $response
            ->withHeader('Content-Type', 'application/rss+xml; charset=utf-8')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** Generates Google Merchant Center RSS 2.0 XML via streaming `XMLWriter` when `google_merchant_feed` is active. */
    public function feed(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->integrations->isActive('google_merchant_feed') || !$this->isStorefrontIndexable()) {
            $disabled = $this->responseFactory->createResponse(404);
            $disabled->getBody()->write('Feed disabled.');

            return $disabled->withHeader('Content-Type', self::TEXT_PLAIN_UTF8)
                ->withHeader('X-Robots-Tag', 'noindex');
        }
        $baseUrl = $this->resolveBaseUrl($request);
        $prefix = $this->resolvePathPrefix();
        $storeUrl = ($prefix === '') ? $baseUrl . '/' : "{$baseUrl}{$prefix}";
        $guestCtx = ['is_authenticated' => false, 'user_id' => null];
        $allCategories = $this->catalogService->getAllCategories();

        $products = $this->catalogService->filterProductsByCategoryAccess(
            $this->catalogService->getActiveProducts(limit: 1000),
            $allCategories,
            $this->viewAccessPolicy,
            $guestCtx
        );
        $services = $this->catalogService->filterServicesByCategoryAccess(
            $this->catalogService->getAllServices(limit: 1000),
            $allCategories,
            $this->viewAccessPolicy,
            $guestCtx
        );

        $freeThreshold = $this->configService !== null ? $this->configService->freeShippingThreshold() : 0.0;
        $courierRate = $this->configService !== null ? $this->configService->shippingCourierPrice() : 0.0;
        $defaultShipLabel = $this->configService !== null
            ? $this->configService->primaryShippingServiceName()
            : 'Standard Shipping';
        $courierLabel = StorefrontWebContextHelper::translateShopKey(
            $this->translator,
            'feed_shipping_courier_label',
            StorefrontWebContextHelper::resolveShopLocale($request),
            $defaultShipLabel
        );

        $writer = new XMLWriter();
        $writer->openMemory();
        $writer->startDocument('1.0', 'UTF-8');
        $writer->setIndent(true);
        $writer->startElement('rss');
        $writer->writeAttribute('version', '2.0');
        $writer->writeAttribute('xmlns:g', self::GOOGLE_FEED_NS);
        $writer->startElement('channel');
        $writer->writeElement('title', 'Ammonly Store - Google Shopping Product Feed');
        $writer->writeElement('link', $storeUrl);
        $writer->writeElement('description', 'Products and technical services catalog at Ammonly Store');

        $feedCtx = [
            'base' => $baseUrl, 'prefix' => $prefix, 'free' => $freeThreshold,
            'rate' => $courierRate, 'courier' => $courierLabel,
        ];
        foreach ($products as $prod) {
            $this->writeProductToXml($writer, $prod, $feedCtx);
            foreach ($prod->variants as $v) {
                if ($v->isActive) {
                    $this->writeVariantToXml($writer, $prod, $v, $feedCtx);
                }
            }
        }
        foreach ($services as $srv) {
            $this->writeServiceToXml($writer, $srv, $baseUrl, $prefix);
        }

        $writer->endElement();
        $writer->endElement();
        $writer->endDocument();

        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($writer->outputMemory());

        return $response
            ->withHeader('Content-Type', 'application/xml; charset=utf-8')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    private function isStorefrontIndexable(): bool
    {
        return $this->indexingPolicy === null || $this->indexingPolicy->isTierIndexable(AppTier::shop());
    }

    /** @param array{base: string, prefix: string, free: float, rate: float, courier: string} $ctx */
    private function writeProductToXml(XMLWriter $w, Product $prod, array $ctx): void
    {
        $rawImg = $prod->primaryImageUrl();
        $img = str_starts_with($rawImg, 'http') ? $rawImg : "{$ctx['base']}{$rawImg}";
        $shipGross = ($ctx['free'] > 0.0 && $prod->salesPriceGross >= $ctx['free']) ? 0.00 : $ctx['rate'];

        $w->startElement('item');
        $w->writeElement('g:id', $prod->sku ?: (string) $prod->id);
        if ($prod->variants !== []) {
            $w->writeElement('g:item_group_id', 'GRP-' . $prod->id);
        }
        $w->writeElement(self::TAG_TITLE, $prod->productName);
        $w->writeElement(self::TAG_DESC, strip_tags($prod->shortDescription ?: $prod->productName));
        $w->writeElement(self::TAG_LINK, "{$ctx['base']}{$ctx['prefix']}/p/" . rawurlencode($prod->slug));
        $w->writeElement(self::TAG_IMAGE, $img);
        $w->writeElement(self::TAG_CONDITION, 'new');
        $w->writeElement(self::TAG_AVAILABILITY, $prod->googleAvailability());
        $w->writeElement(self::TAG_PRICE, number_format($prod->salesPriceGross, 2, '.', '') . ' ' . $prod->currency);
        $this->writeBrandAndCategory($w, $prod->brand(), $prod->googleProductCategory());
        if ($prod->barcode !== null && $prod->barcode !== '') {
            $w->writeElement('g:gtin', $prod->barcode);
        }
        $w->writeElement('g:mpn', $prod->sku ?: $prod->slug);
        $this->writeShippingNode($w, $ctx['courier'], $shipGross, $prod->currency);
        $w->endElement();
    }

    /** @param array{base: string, prefix: string, free: float, rate: float, courier: string} $ctx */
    private function writeVariantToXml(XMLWriter $w, Product $prod, ProductVariant $v, array $ctx): void
    {
        $rawImg = ($v->thumbnailUrl !== null && $v->thumbnailUrl !== '') ? $v->thumbnailUrl : $prod->primaryImageUrl();
        $img = str_starts_with($rawImg, 'http') ? $rawImg : "{$ctx['base']}{$rawImg}";
        $vPrice = $v->priceOverrideGross ?? $prod->salesPriceGross;
        $shipGross = ($ctx['free'] > 0.0 && $vPrice >= $ctx['free']) ? 0.00 : $ctx['rate'];
        $baseMpn = $prod->sku ?: $prod->slug;
        $mpn = $v->variantSku !== '' ? $v->variantSku : $baseMpn;
        $vUrl = "{$ctx['base']}{$ctx['prefix']}/p/" . rawurlencode($prod->slug) . '?variant=' . $v->id;

        $w->startElement('item');
        $w->writeElement('g:id', $v->variantSku !== '' ? $v->variantSku : ($prod->id . '-v' . $v->id));
        $w->writeElement('g:item_group_id', 'GRP-' . $prod->id);
        $w->writeElement(self::TAG_TITLE, $prod->productName . ' - ' . $v->variantName);
        $w->writeElement(self::TAG_DESC, strip_tags($prod->shortDescription ?: $prod->productName));
        $w->writeElement(self::TAG_LINK, $vUrl);
        $w->writeElement(self::TAG_IMAGE, $img);
        $w->writeElement(self::TAG_CONDITION, 'new');
        $w->writeElement(self::TAG_AVAILABILITY, $prod->googleAvailability());
        $w->writeElement(self::TAG_PRICE, number_format($vPrice, 2, '.', '') . ' ' . $prod->currency);
        $this->writeBrandAndCategory($w, $prod->brand(), $prod->googleProductCategory());
        $ean = $v->barcode ?? $prod->barcode;
        if ($ean !== null && $ean !== '') {
            $w->writeElement('g:gtin', $ean);
        }
        $w->writeElement('g:mpn', $mpn);
        $this->writeShippingNode($w, $ctx['courier'], $shipGross, $prod->currency);
        $w->endElement();
    }

    private function writeShippingNode(XMLWriter $w, string $serviceLabel, float $shipGross, string $currency): void
    {
        $companyCountry = $this->configService !== null ? $this->configService->companyCountry() : '';
        $defaultCountry = $this->configService !== null ? $this->configService->defaultCountry() : '';
        $shipCountry = strtoupper(trim($companyCountry !== '' ? $companyCountry : $defaultCountry));
        $w->startElement('g:shipping');
        if ($shipCountry !== '') {
            $w->writeElement('g:country', $shipCountry);
        }
        $w->writeElement('g:service', $serviceLabel);
        $w->writeElement(self::TAG_PRICE, number_format($shipGross, 2, '.', '') . ' ' . $currency);
        $w->endElement();
    }

    private function writeServiceToXml(XMLWriter $w, ShopService $srv, string $baseUrl, string $prefix): void
    {
        $rawImg = $srv->thumbnailUrl ?: '/assets/images/shop/placeholder-product.webp';
        $img = str_starts_with($rawImg, 'http') ? $rawImg : "{$baseUrl}{$rawImg}";

        $w->startElement('item');
        $w->writeElement('g:id', $srv->sku ?: ('SRV-' . $srv->id));
        $w->writeElement(self::TAG_TITLE, $srv->serviceName);
        $w->writeElement(self::TAG_DESC, strip_tags($srv->shortDescription ?: $srv->serviceName));
        $w->writeElement(self::TAG_LINK, "{$baseUrl}{$prefix}/service/" . rawurlencode($srv->slug));
        $w->writeElement(self::TAG_IMAGE, $img);
        $w->writeElement(self::TAG_CONDITION, 'new');
        $w->writeElement(self::TAG_AVAILABILITY, $srv->googleAvailability());
        $w->writeElement(self::TAG_PRICE, number_format($srv->salesPriceGross, 2, '.', '') . ' ' . $srv->currency);
        $this->writeBrandAndCategory($w, $srv->brand(), $srv->googleProductCategory());
        $w->endElement();
    }

    private function writeBrandAndCategory(XMLWriter $w, string $entityBrand, string $gpc): void
    {
        $fallbackBrand = $this->configService !== null ? $this->configService->companyName() : '';
        $brand = $entityBrand !== '' ? $entityBrand : $fallbackBrand;
        if ($brand !== '') {
            $w->writeElement(self::TAG_BRAND, $brand);
        }
        if ($gpc !== '') {
            $w->writeElement(self::TAG_GPC, $gpc);
        }
    }

    private function resolveBaseUrl(ServerRequestInterface $request): string
    {
        $uri = $request->getUri();
        $scheme = ClientIpResolver::resolveScheme($request);
        $rawHost = $request->getHeaderLine('Host') ?: $uri->getHost();
        $cleanHost = strtolower(trim(explode(':', $rawHost)[0]));
        $isTrusted = $cleanHost !== ''
            && preg_match('/^[a-z0-9.-]+$/i', $cleanHost) === 1
            && $this->trustedDomainService->isHostTrusted($rawHost);

        if (!$isTrusted) {
            $envUrl = (string) (getenv('APP_URL') ?: ($_ENV['APP_URL'] ?? ''));
            return $envUrl !== '' ? rtrim($envUrl, '/') : 'https://localhost';
        }
        $port = $uri->getPort();
        $portSuffix = ($port !== null && $port !== 80 && $port !== 443) ? ":{$port}" : '';

        return "{$scheme}://{$cleanHost}{$portSuffix}";
    }

    private function resolvePathPrefix(): string
    {
        return ($this->activeProfile === 'shop'
            || (defined('AMMONLY_APP_PROFILE') && constant('AMMONLY_APP_PROFILE') === 'shop'))
            ? ''
            : '/shop';
    }
}
