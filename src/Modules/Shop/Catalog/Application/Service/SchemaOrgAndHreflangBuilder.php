<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Catalog\Domain\Model\Product;
use App\Modules\Shop\Pages\Domain\Model\ShopPage;

/**
 * Dynamic JSON-LD & Multilingual Hreflang Builder for Storefront SEO.
 *
 * Generates structured data payloads (`Article`, `BlogPosting`, `Product` / `ProductGroup`,
 * `OfferShippingDetails`, `MerchantReturnPolicy`, `BreadcrumbList`) using a configurable schema
 * context URL from integration settings (returns empty string when unconfigured).
 */
final readonly class SchemaOrgAndHreflangBuilder
{
    private const int JSON_SAFE_FLAGS = JSON_HEX_TAG
        | JSON_HEX_AMP
        | JSON_HEX_APOS
        | JSON_HEX_QUOT
        | JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE;

    private string $normalizedContextUrl;

    public function __construct(
        string $schemaContextUrl = '',
        private float $freeShippingThreshold = 0.0,
        private float $standardCourierPrice = 0.0
    ) {
        $this->normalizedContextUrl = rtrim(trim($schemaContextUrl), '/');
    }

    public function contextUrl(): string
    {
        return $this->normalizedContextUrl;
    }

    public function buildArticleJsonLd(
        ShopPage $page,
        string $canonicalUrl,
        string $publisherName = 'Ammonly Store'
    ): string {
        if ($this->normalizedContextUrl === '') {
            return '';
        }

        $allowedTypes = ['Article', 'BlogPosting', 'NewsArticle', 'TechArticle', 'WebPage'];
        $schemaType = in_array($page->schemaType, $allowedTypes, true) ? $page->schemaType : 'Article';

        $payload = [
            '@context'    => $this->normalizedContextUrl,
            '@type'       => $schemaType,
            'headline'    => $page->metaTitle ?: $page->title,
            'description' => $page->metaDescription ?: ($page->excerpt ?? ''),
            'url'         => $canonicalUrl,
            'inLanguage'  => $page->languageCode !== '*' ? $page->languageCode : 'pl-PL',
            'author'      => ['@type' => 'Person', 'name' => $page->authorName ?: $publisherName],
            'publisher'   => ['@type' => 'Organization', 'name' => $publisherName],
        ];

        if ($page->imageUrl !== null && $page->imageUrl !== '') {
            $payload['image'] = [$page->imageUrl];
        }
        if ($page->publishUp !== null || $page->createdAt !== null) {
            $payload['datePublished'] = $page->publishUp ?? $page->createdAt;
        }
        if ($page->updatedAt !== null) {
            $payload['dateModified'] = $page->updatedAt;
        }

        return (string) json_encode($payload, self::JSON_SAFE_FLAGS);
    }

    /**
     * Builds rich Product JSON-LD with OfferShippingDetails, MerchantReturnPolicy, and Variant metadata.
     */
    public function buildProductJsonLd(Product $product, string $canonicalUrl): string
    {
        if ($this->normalizedContextUrl === '') {
            return '';
        }

        $availability = $product->isAvailableForSale()
            ? $this->normalizedContextUrl . '/InStock'
            : $this->normalizedContextUrl . '/OutOfStock';
        $shipValue = ($this->freeShippingThreshold > 0.0 && $product->salesPriceGross >= $this->freeShippingThreshold)
            ? 0.00
            : $this->standardCourierPrice;

        $payload = [
            '@context'    => $this->normalizedContextUrl,
            '@type'       => 'Product',
            'name'        => $product->productName,
            'sku'         => $product->sku ?: ('PROD-' . $product->id),
            'description' => strip_tags($product->shortDescription ?: $product->productName),
            'url'         => $canonicalUrl,
            'offers'      => [
                '@type'                 => 'Offer',
                'url'                   => $canonicalUrl,
                'priceCurrency'         => $product->currency,
                'price'                 => number_format($product->salesPriceGross, 2, '.', ''),
                'availability'          => $availability,
                'shippingDetails'       => [
                    '@type'               => 'OfferShippingDetails',
                    'shippingDestination' => ['@type' => 'DefinedRegion', 'addressCountry' => 'PL'],
                    'shippingRate'        => [
                        '@type'    => 'MonetaryAmount',
                        'value'    => number_format($shipValue, 2, '.', ''),
                        'currency' => $product->currency,
                    ],
                ],
                'hasMerchantReturnPolicy' => [
                    '@type'                => 'MerchantReturnPolicy',
                    'applicableCountry'    => 'PL',
                    'returnPolicyCategory' => $this->normalizedContextUrl . '/MerchantReturnFiniteReturnWindow',
                    'merchantReturnDays'   => 14,
                    'returnMethod'         => $this->normalizedContextUrl . '/ReturnByMail',
                ],
            ],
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

    /** @param list<array{label: string, url: string}> $breadcrumbs */
    public function buildBreadcrumbJsonLd(array $breadcrumbs, string $baseUrl = ''): string
    {
        if ($this->normalizedContextUrl === '' || $breadcrumbs === []) {
            return '';
        }

        $cleanBase = rtrim($baseUrl, '/');
        $elements = [];
        foreach (array_values($breadcrumbs) as $idx => $crumb) {
            $url = (string) ($crumb['url'] ?? '');
            $fullUrl = ($cleanBase !== '' && str_starts_with($url, '/')) ? $cleanBase . $url : $url;
            $elements[] = [
                '@type'    => 'ListItem',
                'position' => $idx + 1,
                'name'     => (string) ($crumb['label'] ?? ''),
                'item'     => $fullUrl,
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
    public function buildHreflangTags(array $languageUrls, string $defaultLang = 'pl-PL'): array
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
