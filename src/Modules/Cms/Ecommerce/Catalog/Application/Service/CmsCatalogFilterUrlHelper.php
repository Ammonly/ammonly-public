<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Category;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\CmsSupplier;

/**
 * Pure query-parameter normalizer, URL builder, and removable filter chip generator
 * supporting both single-value and multi-value storefront facets (`brand[]`, `attr[code][]`).
 *
 * @package App\Modules\Cms\Ecommerce\Catalog\Application\Service
 */
final readonly class CmsCatalogFilterUrlHelper
{
    private const string SUPPLIER_ROUTE_PREFIX = '/cms/supplier/';

    /**
     * Parses single or multi-value `brand[]` / `supplier[]` query parameters into unique clean slugs.
     *
     * @param array<string, mixed> $queryParams
     * @return list<string>
     */
    public static function extractBrandSlugs(array $queryParams): array
    {
        $raw = [];
        foreach (['brand', 'supplier'] as $key) {
            $raw = array_merge($raw, self::collectRawBrandValues($queryParams[$key] ?? null));
        }

        $slugs = [];
        foreach ($raw as $candidate) {
            $clean = trim($candidate);
            $valid = $clean !== '' && preg_match('/^[a-zA-Z0-9_-]{1,128}$/', $clean) === 1;
            if ($valid && !in_array($clean, $slugs, true)) {
                $slugs[] = $clean;
            }
        }

        return $slugs;
    }

    /** @return list<string> */
    private static function collectRawBrandValues(mixed $val): array
    {
        if (is_array($val)) {
            $out = [];
            foreach ($val as $item) {
                if (is_scalar($item)) {
                    $out[] = (string) $item;
                }
            }
            return $out;
        }
        return is_scalar($val) ? explode(',', (string) $val) : [];
    }

    /**
     * Parses single (`attr[k]=v`) or multi-value (`attr[k][]=v1&attr[k][]=v2`) attribute filters.
     *
     * @param array<string, mixed> $queryParams
     * @return array<string, list<string>>
     */
    public static function extractAttributeFilters(array $queryParams): array
    {
        $attrs = [];
        if (!is_array($queryParams['attr'] ?? null)) {
            return [];
        }
        $maxFilters = max(1, min(30, (int) RuntimeSettingResolver::getFloat(
            'cms.catalog_max_attr_filters',
            default: 10.0
        )));
        foreach ($queryParams['attr'] as $k => $v) {
            if (count($attrs) >= $maxFilters) {
                break;
            }
            $cleanK = substr(preg_replace('/[^a-z0-9_-]/i', '', (string) $k) ?? '', 0, 64);
            if ($cleanK === '') {
                continue;
            }
            $vals = self::normalizeAttributeValueList($v);
            if ($vals !== []) {
                $attrs[$cleanK] = $vals;
            }
        }

        return $attrs;
    }

    /**
     * Builds a clean storefront catalog URL preserving scalar and multi-value facet parameters.
     *
     * @param array<string, mixed> $filters
     * @param array<string, mixed> $overrides
     */
    public static function buildUrlWithQuery(string $baseUrl, array $filters, array $overrides = []): string
    {
        $merged = array_merge($filters, $overrides);
        $query = [];
        foreach (['q', 'category', 'supplier', 'min_price', 'max_price', 'sort', 'view'] as $k) {
            $val = trim((string) ($merged[$k] ?? ''));
            if (self::shouldIncludeQueryScalar($baseUrl, $k, $val)) {
                $query[$k] = $val;
            }
        }
        $brands = self::normalizeSlugList($merged['brand'] ?? []);
        if ($brands !== [] && !str_starts_with($baseUrl, self::SUPPLIER_ROUTE_PREFIX)) {
            unset($query['supplier']);
            $query['brand'] = count($brands) === 1 ? $brands[0] : $brands;
        }
        if (!empty($merged['in_stock'])) {
            $query['in_stock'] = '1';
        }
        $attrQuery = self::extractCleanAttrMap($merged['attr'] ?? null);
        if ($attrQuery !== []) {
            $query['attr'] = $attrQuery;
        }
        if (isset($merged['page']) && (int) $merged['page'] > 1) {
            $query['page'] = (int) $merged['page'];
        }

        $qs = http_build_query($query);
        if ($qs === '') {
            return $baseUrl;
        }

        return $baseUrl . '?' . $qs;
    }

    /**
     * Generates removable active filter chips supporting both multi-value brands and attributes.
     *
     * @param array<string, mixed> $filters
     * @param list<CmsSupplier>   $suppliers
     * @return list<array{label: string, remove_url: string}>
     */
    public static function buildRemovableFilterPills(
        string $baseUrl,
        array $filters,
        ?Category $cat,
        array $suppliers,
        string $currencyCode = ''
    ): array {
        $pills = [];
        $isSearchRoute = str_starts_with($baseUrl, '/cms/search');
        if (($filters['q'] ?? '') !== '' && !$isSearchRoute) {
            $pills[] = [
                'label'      => '"' . $filters['q'] . '"',
                'remove_url' => self::buildUrlWithQuery($baseUrl, $filters, ['q' => '']),
            ];
        }
        if ($cat !== null && !str_starts_with($baseUrl, '/cms/category/')) {
            $pills[] = [
                'label'      => $cat->name,
                'remove_url' => self::buildUrlWithQuery($baseUrl, $filters, ['category' => '']),
            ];
        }
        if (!str_starts_with($baseUrl, self::SUPPLIER_ROUTE_PREFIX)) {
            $pills = array_merge($pills, self::buildBrandPills($baseUrl, $filters, $suppliers));
        }
        if (($filters['min_price'] ?? '') !== '' || ($filters['max_price'] ?? '') !== '') {
            $minLbl = ($filters['min_price'] ?? '') !== '' ? (string) $filters['min_price'] : '0';
            $maxLbl = ($filters['max_price'] ?? '') !== '' ? (string) $filters['max_price'] : 'max';
            $curSuffix = trim($currencyCode) !== '' ? ' ' . strtoupper(trim($currencyCode)) : '';
            $pills[] = [
                'label'      => $minLbl . ' - ' . $maxLbl . $curSuffix,
                'remove_url' => self::buildUrlWithQuery($baseUrl, $filters, ['min_price' => '', 'max_price' => '']),
            ];
        }
        if (!empty($filters['in_stock'])) {
            $pills[] = [
                'label'      => 'Available',
                'remove_url' => self::buildUrlWithQuery($baseUrl, $filters, ['in_stock' => false]),
            ];
        }

        return array_merge($pills, self::buildAttributePills($baseUrl, $filters));
    }

    /**
     * @param array<string, mixed> $filters
     * @param list<CmsSupplier>   $suppliers
     * @return list<array{label: string, remove_url: string}>
     */
    private static function buildBrandPills(string $baseUrl, array $filters, array $suppliers): array
    {
        $selectedBrands = self::normalizeSlugList($filters['brand'] ?? []);
        if ($selectedBrands === [] && trim((string) ($filters['supplier'] ?? '')) !== '') {
            $selectedBrands = [trim((string) $filters['supplier'])];
        }
        $nameBySlug = [];
        foreach ($suppliers as $sup) {
            $nameBySlug[$sup->slug] = $sup->name;
        }
        $pills = [];
        foreach ($selectedBrands as $slug) {
            $remaining = array_values(array_filter(
                $selectedBrands,
                static fn(string $s): bool => $s !== $slug
            ));
            $pills[] = [
                'label'      => $nameBySlug[$slug] ?? $slug,
                'remove_url' => self::buildUrlWithQuery(
                    $baseUrl,
                    $filters,
                    ['brand' => $remaining, 'supplier' => count($remaining) === 1 ? $remaining[0] : '']
                ),
            ];
        }

        return $pills;
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<array{label: string, remove_url: string}>
     */
    private static function buildAttributePills(string $baseUrl, array $filters): array
    {
        $pills = [];
        $rawAttrs = is_array($filters['attr'] ?? null) ? $filters['attr'] : [];
        foreach ($rawAttrs as $code => $rawVal) {
            $vals = self::normalizeAttributeValueList($rawVal);
            foreach ($vals as $val) {
                $nextAttr = $rawAttrs;
                $remaining = array_values(array_filter($vals, static fn(string $v): bool => $v !== $val));
                if ($remaining === []) {
                    unset($nextAttr[$code]);
                } else {
                    $nextAttr[$code] = $remaining;
                }
                $pills[] = [
                    'label'      => ucfirst((string) $code) . ': ' . $val,
                    'remove_url' => self::buildUrlWithQuery($baseUrl, $filters, ['attr' => $nextAttr]),
                ];
            }
        }

        return $pills;
    }

    private static function shouldIncludeQueryScalar(string $baseUrl, string $key, string $val): bool
    {
        if ($val === '' || ($key === 'sort' && $val === 'newest') || ($key === 'view' && $val === 'grid')) {
            return false;
        }
        $isCatRoute = $key === 'category' && str_starts_with($baseUrl, '/cms/category/');
        $isSupRoute = $key === 'supplier' && str_starts_with($baseUrl, self::SUPPLIER_ROUTE_PREFIX);

        return !$isCatRoute && !$isSupRoute;
    }

    /** @return array<string, string|list<string>> */
    private static function extractCleanAttrMap(mixed $rawAttrs): array
    {
        if (!is_array($rawAttrs)) {
            return [];
        }
        $clean = [];
        foreach ($rawAttrs as $aCode => $aVal) {
            $vals = self::normalizeAttributeValueList($aVal);
            if ($vals !== []) {
                $clean[(string) $aCode] = count($vals) === 1 ? $vals[0] : $vals;
            }
        }

        return $clean;
    }

    /** @return list<string> */
    private static function normalizeAttributeValueList(mixed $raw): array
    {
        $candidates = [];
        if (is_array($raw)) {
            $candidates = $raw;
        } elseif (is_scalar($raw)) {
            $candidates = [(string) $raw];
        }
        $maxValues = max(1, min(30, (int) RuntimeSettingResolver::getFloat(
            'cms.catalog_max_attr_values',
            default: 10.0
        )));
        $out = [];
        foreach ($candidates as $item) {
            if (count($out) >= $maxValues) {
                break;
            }
            if (!is_scalar($item)) {
                continue;
            }
            $trimmed = mb_substr(trim((string) $item), 0, 128);
            if ($trimmed !== '' && !in_array($trimmed, $out, true)) {
                $out[] = $trimmed;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function normalizeSlugList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $trimmed = trim((string) $item);
            if ($trimmed !== '' && !in_array($trimmed, $out, true)) {
                $out[] = $trimmed;
            }
        }

        return $out;
    }
}
