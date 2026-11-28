<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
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
    private const string XML_HEADER = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
    private const string SITEMAP_NS = 'https://www.sitemaps.org/schemas/sitemap/0.9';
    private const string GOOGLE_FEED_NS = 'https://base.google.com/ns/1.0';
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

    public function __construct(
        private ShopCatalogService $catalogService,
        private ShopPageService $pageService,
        private ResponseFactoryInterface $responseFactory,
        private string $activeProfile = '',
        private TrustedDomainService $trustedDomainService = new TrustedDomainService(),
        ?StorefrontViewAccessPolicy $viewAccessPolicy = null,
        private ?StorefrontConfigService $configService = null,
        private ?TranslatorInterface $translator = null
    ) {
        $this->viewAccessPolicy = $viewAccessPolicy ?? new StorefrontViewAccessPolicy();
    }

    public function robots(ServerRequestInterface $request): ResponseInterface
    {
        $baseUrl = $this->resolveBaseUrl($request);
        $prefix = $this->resolvePathPrefix();

        $content = "# Ammonly Storefront robots.txt\n"
            . "User-agent: *\n"
            . "Allow: /\n"
            . "Allow: {$prefix}/products\n"
            . "Allow: {$prefix}/services\n"
            . "Allow: {$prefix}/categories\n"
            . "Allow: {$prefix}/category/\n"
            . "Allow: {$prefix}/supplier/\n"
            . "Allow: {$prefix}/p/\n"
            . "Allow: {$prefix}/page/\n"
            . "Allow: {$prefix}/feed.xml\n"
            . "Allow: {$prefix}/google-shopping.xml\n"
            . "Allow: {$prefix}/feeds/ceneo.xml\n"
            . "Allow: {$prefix}/llms.txt\n"
            . "Disallow: {$prefix}/cart\n"
            . "Disallow: {$prefix}/checkout\n"
            . "Disallow: {$prefix}/account\n"
            . "Disallow: {$prefix}/login\n"
            . "Disallow: {$prefix}/register\n"
            . "Disallow: /api/\n\n"
            . "Sitemap: {$baseUrl}{$prefix}/sitemap.xml\n";

        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($content);

        return $response
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withHeader('X-Robots-Tag', 'all');
    }

    public function sitemap(ServerRequestInterface $request): ResponseInterface
    {
        $baseUrl = $this->resolveBaseUrl($request);
        $prefix = $this->resolvePathPrefix();
        $today = date('Y-m-d');
        $guestCtx = ['is_authenticated' => false, 'user_id' => null];

        $entries = [];
        $homeUrl = ($prefix === '') ? $baseUrl . '/' : "{$baseUrl}{$prefix}";
        $entries[] = $this->formatUrlEntry($homeUrl, 'daily', '1.0', $today);
        $entries[] = $this->formatUrlEntry("{$baseUrl}{$prefix}/products", 'daily', '0.9', $today);
        $entries[] = $this->formatUrlEntry("{$baseUrl}{$prefix}/services", 'weekly', '0.8', $today);
        $entries[] = $this->formatUrlEntry("{$baseUrl}{$prefix}/categories", 'weekly', '0.8', $today);

        $allCategories = $this->catalogService->getAllCategories();
        $visibleCategories = $this->catalogService->filterAccessibleCategories(
            $allCategories,
            $this->viewAccessPolicy,
            $guestCtx
        );
        foreach ($visibleCategories as $cat) {
            $entries[] = $this->formatUrlEntry(
                "{$baseUrl}{$prefix}/category/" . rawurlencode($cat->slug), 'weekly', '0.8', $today
            );
        }

        $products = $this->catalogService->filterProductsByCategoryAccess(
            $this->catalogService->getActiveProducts(limit: 1000),
            $allCategories,
            $this->viewAccessPolicy,
            $guestCtx
        );
        foreach ($products as $prod) {
            $entries[] = $this->formatUrlEntry(
                "{$baseUrl}{$prefix}/p/" . rawurlencode($prod->slug), 'daily', '0.7', $today
            );
        }

        foreach ($this->catalogService->getSuppliers() as $supp) {
            $entries[] = $this->formatUrlEntry(
                "{$baseUrl}{$prefix}/supplier/" . rawurlencode($supp->slug), 'weekly', '0.7', $today
            );
        }

        $pages = $this->pageService->filterAccessiblePages(
            $this->pageService->getNavigationPages(),
            $this->viewAccessPolicy,
            $guestCtx
        );
        foreach ($pages as $page) {
            if ($this->catalogService->isCategoryIdAccessible(
                $page->categoryId, $allCategories, $this->viewAccessPolicy, $guestCtx
            )) {
                $entries[] = $this->formatUrlEntry(
                    "{$baseUrl}{$prefix}/page/" . rawurlencode($page->slug), 'monthly', '0.5', $today
                );
            }
        }

        $xml = self::XML_HEADER
            . '<urlset xmlns="' . self::SITEMAP_NS . "\">\n"
            . implode("\n", $entries) . "\n"
            . '</urlset>';

        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($xml);

        return $response
            ->withHeader('Content-Type', 'application/xml; charset=utf-8')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** Generates Google Merchant Center RSS 2.0 XML via streaming `XMLWriter` with shipping & variants. */
    public function feed(ServerRequestInterface $request): ResponseInterface
    {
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

        $freeThreshold = $this->configService?->freeShippingThreshold() ?? 0.0;
        $courierRate = $this->configService?->shippingCourierPrice() ?? 0.0;
        $defaultShipLabel = $this->configService?->primaryShippingServiceName() ?? 'Standard Courier';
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
            'base'    => $baseUrl,
            'prefix'  => $prefix,
            'free'    => $freeThreshold,
            'rate'    => $courierRate,
            'courier' => $courierLabel,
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
        $w->startElement('g:shipping');
        $w->writeElement('g:country', 'PL');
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
        $brand = $entityBrand !== '' ? $entityBrand : ($this->configService?->companyName() ?? '');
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
        $scheme = \App\Core\Security\Http\ClientIpResolver::resolveScheme($request);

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

    private function resolvePathPrefix(): string { return $this->isShopProfile() ? '' : '/shop'; }

    private function isShopProfile(): bool
    {
        return $this->activeProfile === 'shop'
            || (defined('AMMONLY_APP_PROFILE') && constant('AMMONLY_APP_PROFILE') === 'shop');
    }

    private function formatUrlEntry(string $loc, string $changefreq, string $priority, ?string $lastmod = null): string
    {
        $escapedLoc = htmlspecialchars($loc, ENT_XML1 | ENT_COMPAT, 'UTF-8');
        $mod = ($lastmod !== null && $lastmod !== '') ? "    <lastmod>{$lastmod}</lastmod>\n" : '';

        return "  <url>\n    <loc>{$escapedLoc}</loc>\n{$mod}"
            . "    <changefreq>{$changefreq}</changefreq>\n    <priority>{$priority}</priority>\n  </url>";
    }
}
