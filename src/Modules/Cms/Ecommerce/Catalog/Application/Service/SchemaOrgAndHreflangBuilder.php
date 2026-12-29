<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Seo\Application\Service\KnowledgeGraphSchemaBuilder;
use App\Core\Settings\Domain\Service\TierPriceDisplayModeResolver;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Product;
use App\Modules\Cms\Start\Pages\Domain\Model\CmsPage;

/**
 * Storefront JSON-LD (`Product`, `OfferShippingDetails`, `MerchantReturnPolicy`) & Hreflang Builder.
 *
 * Delegates tier-agnostic `Article` / `TechArticle` / `VideoObject` / `CollectionPage` / `BreadcrumbList`
 * `@graph` construction to `App\Core\Seo\Application\Service\KnowledgeGraphSchemaBuilder`.
 */
final readonly class SchemaOrgAndHreflangBuilder
{
    private const int JSON_SAFE_FLAGS = JSON_HEX_TAG
        | JSON_HEX_AMP
        | JSON_HEX_APOS
        | JSON_HEX_QUOT
        | JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE;

    private const string DEFAULT_PUBLISHER = 'Ammonly Store';

    private string $normalizedContextUrl;
    private string $normalizedDefaultCountry;
    private string $normalizedPriceDisplayMode;
    private KnowledgeGraphSchemaBuilder $graphBuilder;

    public function __construct(
        string $schemaContextUrl = '',
        private float $freeShippingThreshold = 0.0,
        private float $standardCourierPrice = 0.0,
        string $defaultCountry = '',
        private string $defaultLanguage = 'en',
        string $publisherName = self::DEFAULT_PUBLISHER,
        string $publisherLogoUrl = '',
        string $priceDisplayMode = 'gross',
    ) {
        $this->normalizedContextUrl = rtrim(trim($schemaContextUrl), '/');
        $this->normalizedDefaultCountry = strtoupper(trim($defaultCountry));
        $this->normalizedPriceDisplayMode = TierPriceDisplayModeResolver::normalizeSetting($priceDisplayMode);
        $this->graphBuilder = new KnowledgeGraphSchemaBuilder(
            $this->normalizedContextUrl,
            $this->defaultLanguage,
            $publisherName,
            $publisherLogoUrl
        );
    }

    public function contextUrl(): string
    {
        return $this->normalizedContextUrl;
    }

    public function knowledgeGraphBuilder(): KnowledgeGraphSchemaBuilder
    {
        return $this->graphBuilder;
    }

    public function buildArticleJsonLd(
        CmsPage $page,
        string $canonicalUrl,
        string $publisherName = self::DEFAULT_PUBLISHER,
        ?string $articleSection = null
    ): string {
        $graphJson = $this->graphBuilder->buildArticleGraphJsonLd(
            $page,
            $canonicalUrl,
            [],
            [],
            $articleSection,
            $publisherName
        );
        if ($graphJson === '') {
            return '';
        }
        $decoded = json_decode($graphJson, true);
        $firstNode = is_array($decoded['@graph'][0] ?? null) ? $decoded['@graph'][0] : [];
        if ($firstNode === []) {
            return '';
        }

        return (string) json_encode(
            array_merge(['@context' => $this->normalizedContextUrl], $firstNode),
            self::JSON_SAFE_FLAGS
        );
    }

    /**
     * @param list<array{label: string, url: string}> $breadcrumbs
     * @param list<array{
     *     id: string, title: string, embed_url: string, thumbnail_url: string,
     *     start?: int, upload_date?: ?string
     * }> $videos
     */
    public function buildKnowledgeGraphJsonLd(
        CmsPage $page,
        string $canonicalUrl,
        array $breadcrumbs = [],
        array $videos = [],
        ?string $articleSection = null,
        string $baseUrl = '',
        string $publisherName = self::DEFAULT_PUBLISHER
    ): string {
        if ($breadcrumbs === [] && $videos === []) {
            return $this->buildArticleJsonLd($page, $canonicalUrl, $publisherName, $articleSection);
        }

        return $this->graphBuilder->buildArticleGraphJsonLd(
            $page,
            $canonicalUrl,
            count($breadcrumbs) >= 2 ? $breadcrumbs : [],
            $videos,
            $articleSection,
            $publisherName,
            $baseUrl
        );
    }

    /**
     * @param list<array{label: string, url: string}> $breadcrumbs
     */
    public function buildCategoryCollectionJsonLd(
        string $title,
        ?string $description,
        string $canonicalUrl,
        array $breadcrumbs = [],
        string $baseUrl = ''
    ): string {
        return $this->graphBuilder->buildCollectionPageJsonLd(
            $title,
            $description,
            $canonicalUrl,
            count($breadcrumbs) >= 2 ? $breadcrumbs : [],
            $baseUrl
        );
    }

    /**
     * Builds rich Product JSON-LD with OfferShippingDetails, MerchantReturnPolicy, and Variant metadata.
     */
    public function buildProductJsonLd(
        Product $product,
        string $canonicalUrl,
        ?string $priceDisplayMode = null
    ): string {
        if ($this->normalizedContextUrl === '') {
            return '';
        }
        $effMode = $priceDisplayMode !== null
            ? TierPriceDisplayModeResolver::normalizeSetting($priceDisplayMode)
            : $this->normalizedPriceDisplayMode;
        $payload = [
            '@context'    => $this->normalizedContextUrl,
            '@type'       => 'Product',
            'name'        => $product->productName,
            'sku'         => $product->sku ?: ('PROD-' . $product->id),
            'description' => strip_tags($product->shortDescription ?: $product->productName),
            'url'         => $canonicalUrl,
            'offers'      => $this->buildOfferPayload($product, $canonicalUrl, $effMode),
        ];

        if ($product->barcode !== null && $product->barcode !== '') {
            $payload['gtin13'] = $product->barcode;
        }
        if ($product->thumbnailUrl !== null && $product->thumbnailUrl !== '') {
            $payload['image'] = [$product->thumbnailUrl];
        }
        if ($product->variants !== []) {
            $payload['productGroupID'] = 'GRP-' . $product->id;
            $payload['hasVariant'] = array_map(
                static fn($v): array => [
                    '@type' => 'Product',
                    'name'  => $v->variantName,
                    'sku'   => $v->variantSku !== '' ? $v->variantSku : ('VAR-' . $v->id),
                ],
                $product->variants
            );
        }

        return (string) json_encode($payload, self::JSON_SAFE_FLAGS);
    }

    /** @return array<string, mixed> */
    private function buildOfferPayload(Product $product, string $canonicalUrl, string $effMode): array
    {
        $isNetOffer = TierPriceDisplayModeResolver::defaultDisplayMode($effMode) === 'net';
        $availability = $product->isAvailableForSale()
            ? $this->normalizedContextUrl . '/InStock'
            : $this->normalizedContextUrl . '/OutOfStock';
        $shipValue = ($this->freeShippingThreshold > 0.0 && $product->salesPriceGross >= $this->freeShippingThreshold)
            ? 0.00
            : $this->standardCourierPrice;

        $shippingDetails = [
            '@type'        => 'OfferShippingDetails',
            'shippingRate' => [
                '@type'    => 'MonetaryAmount',
                'value'    => number_format($shipValue, 2, '.', ''),
                'currency' => $product->currency,
            ],
        ];
        $returnPolicy = [
            '@type'                => 'MerchantReturnPolicy',
            'returnPolicyCategory' => $this->normalizedContextUrl . '/MerchantReturnFiniteReturnWindow',
            'merchantReturnDays'   => 14,
            'returnMethod'         => $this->normalizedContextUrl . '/ReturnByMail',
        ];
        if ($this->normalizedDefaultCountry !== '') {
            $shippingDetails['shippingDestination'] = [
                '@type'          => 'DefinedRegion',
                'addressCountry' => $this->normalizedDefaultCountry,
            ];
            $returnPolicy['applicableCountry'] = $this->normalizedDefaultCountry;
        }

        $offerPrice = number_format($isNetOffer ? $product->salesPriceNet : $product->salesPriceGross, 2, '.', '');
        $offer = [
            '@type'                   => 'Offer',
            'url'                     => $canonicalUrl,
            'priceCurrency'           => $product->currency,
            'price'                   => $offerPrice,
            'availability'            => $availability,
            'shippingDetails'         => $shippingDetails,
            'hasMerchantReturnPolicy' => $returnPolicy,
        ];
        if ($isNetOffer) {
            $offer['priceSpecification'] = [
                '@type'                 => 'UnitPriceSpecification',
                'price'                 => $offerPrice,
                'priceCurrency'         => $product->currency,
                'valueAddedTaxIncluded' => false,
            ];
        }

        return $offer;
    }

    /** @param list<array{label: string, url: string}> $breadcrumbs */
    public function buildBreadcrumbJsonLd(array $breadcrumbs, string $baseUrl = ''): string
    {
        if ($this->normalizedContextUrl === '' || $breadcrumbs === []) {
            return '';
        }
        $cleanBase = rtrim(trim($baseUrl), '/');
        $elements = [];
        foreach (array_values($breadcrumbs) as $idx => $crumb) {
            $rawUrl = (string) ($crumb['url'] ?? '');
            $elements[] = [
                '@type'    => 'ListItem',
                'position' => $idx + 1,
                'name'     => (string) ($crumb['label'] ?? ''),
                'item'     => ($cleanBase !== '' && str_starts_with($rawUrl, '/')) ? $cleanBase . $rawUrl : $rawUrl,
            ];
        }

        return (string) json_encode([
            '@context'        => $this->normalizedContextUrl,
            '@type'           => 'BreadcrumbList',
            'itemListElement' => $elements,
        ], self::JSON_SAFE_FLAGS);
    }

    /**
     * @param array<string, string> $languageUrls
     * @return list<array{hreflang: string, href: string}>
     */
    public function buildHreflangTags(array $languageUrls, string $defaultLang = 'en'): array
    {
        if ($languageUrls === []) {
            return [];
        }
        $tags = [];
        foreach ($languageUrls as $langCode => $href) {
            $cleanLang = strtolower(trim((string) $langCode));
            $cleanHref = trim((string) $href);
            if ($cleanLang === '' || $cleanHref === '' || $cleanLang === '*') {
                continue;
            }
            $tags[] = ['hreflang' => $cleanLang, 'href' => $cleanHref];
        }
        $xDefaultHref = $languageUrls[$defaultLang] ?? reset($languageUrls);
        if (is_string($xDefaultHref) && trim($xDefaultHref) !== '' && $tags !== []) {
            $tags[] = ['hreflang' => 'x-default', 'href' => trim($xDefaultHref)];
        }

        return $tags;
    }
}
