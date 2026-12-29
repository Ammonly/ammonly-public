<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Repository\DeclarativeSyncCatalogReaderInterface;
use App\Core\Sync\Domain\Support\BootstrapSyncCatalogDefaults;

/**
 * Pure domain payload builder translating Workspace catalog records (`mod_products_records`,
 * `mod_services_records`) into CMS (`mod_*`) payloads including logistics, parcel locker sizes,
 * sale windows, and EU GPSR attributes without cross-tier foreign-key columns.
 *
 * @package App\Core\Sync\Domain\Service
 */
final readonly class WorkflowCmsCatalogPayloadBuilder
{
    private DeclarativeSyncCatalogReaderInterface $catalogReader;

    public function __construct(?DeclarativeSyncCatalogReaderInterface $catalogReader = null)
    {
        $this->catalogReader = $catalogReader ?? new BootstrapSyncCatalogDefaults();
    }

    /**
     * @param array<string, mixed> $row
     * @param array{for_sale: int, access: int} $flags
     * @param array{
     *     supplier: array<int, int>, category: array<int, int>, skuImage: array<string, string>,
     *     skuCatSlug: array<string, string>, catBySlug: array<string, int>,
     *     taxRatesById?: array<int, float>, taxClassesById?: array<int, string>
     * } $maps
     * @param array<string, mixed> $defaults
     * @return array{0: array<string, mixed>, 1: bool}
     */
    public function buildItemPayload(
        array $row,
        bool $isProduct,
        int $sourceId,
        string $slug,
        array $flags,
        array $maps,
        array $defaults = []
    ): array {
        unset($sourceId);
        $nameCol = $isProduct ? 'product_name' : 'service_name';
        $modMeta = $this->resolveItemModuleMetadata($isProduct, $defaults);
        $sku = trim((string) ($row['sku'] ?? ''));
        $taxRate = $this->resolveItemTaxRate($row, $maps['taxRatesById'] ?? [], $modMeta);
        $taxClass = $this->resolveItemTaxClass($row, $maps['taxClassesById'] ?? []);
        $gross = round((float) ($row['sales_price'] ?? 0.0), 2);
        $net = round($gross / (1.0 + ($taxRate / 100.0)), 2);
        [$cmsSupId, $cmsCatId, $hasCat] = $this->resolveItemLinks(
            $row, $sku, $maps['supplier'], $maps['category'], $maps['skuCatSlug'], $maps['catBySlug'], !$isProduct
        );
        $thumb = $this->resolveThumbnailUrl($row, $sku, $maps['skuImage']);
        $payload = [
            'supplier_id'        => $cmsSupId,
            $nameCol             => (string) $row[$nameCol],
            'slug'               => $slug,
            'category_id'        => $cmsCatId,
            'sales_price_gross'  => $gross,
            'sales_price_net'    => $net,
            'tax_rate'           => $taxRate,
            'tax_class'          => $taxClass,
            'currency'           => $this->resolveItemCurrency($row, $modMeta),
            'unit'               => $this->resolveItemUnit($row, $modMeta),
            'is_for_sale'        => $flags['for_sale'],
            'sku'                => $sku !== '' ? $sku : null,
            'thumbnail_url'      => $thumb,
            'short_description'  => $row['short_description'] ?? null,
            'full_description'   => $row['full_description'] ?? null,
            'sale_start_date'    => $row['sales_start_date'] ?? ($row['sale_start_date'] ?? null),
            'sale_end_date'      => $row['sales_end_date'] ?? ($row['sale_end_date'] ?? null),
            'special_access'     => $flags['access'],
        ];
        if ($isProduct) {
            $this->appendProductLogisticsAndGpsr($payload, $row, $thumb, $modMeta);
        }

        return [$payload, $hasCat];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function filterUpdatePayload(array $payload, ?int $existingId, bool $hasExplicitCategory = true): array
    {
        if ($existingId === null) {
            return $payload;
        }
        unset($payload['slug'], $payload['is_featured']);
        if (!$hasExplicitCategory) {
            unset($payload['category_id']);
        }
        $optionalCols = [
            'logo_url', 'website', 'description', 'image_url', 'thumbnail_url', 'images',
            'short_description', 'full_description', 'gpsr_safety_warnings', 'ce_certificate_url',
            'google_product_category', 'template_id',
        ];
        foreach ($optionalCols as $col) {
            if (array_key_exists($col, $payload) && $payload[$col] === null) {
                unset($payload[$col]);
            }
        }

        return $payload;
    }

    public function slugify(string $text, string $fallback): string
    {
        $latin = strtr($text, [
            "\u{0105}" => 'a', "\u{0107}" => 'c', "\u{0119}" => 'e', "\u{0142}" => 'l',
            "\u{0144}" => 'n', "\u{00f3}" => 'o', "\u{015b}" => 's', "\u{017a}" => 'z',
            "\u{017c}" => 'z', "\u{0104}" => 'a', "\u{0106}" => 'c', "\u{0118}" => 'e',
            "\u{0141}" => 'l', "\u{0143}" => 'n', "\u{00d3}" => 'o', "\u{015a}" => 's',
            "\u{0179}" => 'z', "\u{017b}" => 'z',
            "\u{00e4}" => 'ae', "\u{00f6}" => 'oe', "\u{00fc}" => 'ue', "\u{00df}" => 'ss',
            "\u{00c4}" => 'ae', "\u{00d6}" => 'oe', "\u{00dc}" => 'ue',
        ]);
        $slug = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $latin), '-'));

        return $slug !== '' ? $slug : $fallback;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function buildSupplierPayload(array $row, int $sourceId, string $slug, int $isPublic, int $sa): array
    {
        unset($sourceId);

        return [
            'name'                   => (string) $row['name'],
            'slug'                   => $slug,
            'logo_url'               => $row['logo_url'] ?? null,
            'website'                => $row['website'] ?? null,
            'email'                  => $row['email'] ?? null,
            'postal_address'         => $row['postal_address'] ?? null,
            'country_code'           => $row['country_code'] ?? null,
            'eu_responsible_name'    => $row['eu_responsible_name'] ?? null,
            'eu_responsible_address' => $row['eu_responsible_address'] ?? null,
            'eu_responsible_email'   => $row['eu_responsible_email'] ?? null,
            'safety_info'            => $row['safety_info'] ?? null,
            'description'            => $row['description'] ?? null,
            'is_public'              => $isPublic,
            'sort_order'             => (int) ($row['sort_order'] ?? 0),
            'special_access'         => $sa,
        ];
    }

    /** @param array<string, mixed> $row @param array<int, int> $parentMap @return array<string, mixed> */
    public function buildCategoryPayload(
        array $row, string $slug, array $parentMap, ?int $defaultTemplateId, int $isActive, int $sa
    ): array {
        $rawParentId = isset($row['parent_id']) && (int) $row['parent_id'] > 0 ? (int) $row['parent_id'] : null;
        $inactiveAccess = $sa !== 1 ? $sa : 0;
        $targetAccess = ($isActive === 1 && $sa === 1) ? 1 : $inactiveAccess;

        return [
            'category_name'           => (string) $row['category_name'],
            'slug'                    => $slug,
            'parent_id'               => $rawParentId !== null ? ($parentMap[$rawParentId] ?? null) : null,
            'category_scope'          => $row['category_scope'] ?? 'both',
            'language_code'           => $row['language_code'] ?? '*',
            'association_key'         => $row['association_key'] ?? null,
            'template_id'             => $defaultTemplateId,
            'view_access'             => $row['view_access'] ?? 'guest',
            'default_sort_mode'       => $row['default_sort_mode'] ?? 'manual_order',
            'description'             => $row['description'] ?? null,
            'image_url'               => $row['image_url'] ?? null,
            'meta_title'              => $row['meta_title'] ?? null,
            'meta_description'        => $row['meta_description'] ?? null,
            'google_product_category' => $row['google_product_category'] ?? null,
            'sort_order'              => (int) ($row['sort_order'] ?? 0),
            'special_access'          => $targetAccess,
        ];
    }

    /**
     * Orders categories topologically so parents precede children (preserving tie order and breaking cycles safely).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function sortCategoriesParentsFirst(array $rows): array
    {
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }
        $ordered = [];
        $placed = [];
        foreach ($rows as $row) {
            $chain = [];
            $seen = [];
            $curId = (int) $row['id'];
            while ($curId > 0 && isset($byId[$curId]) && !isset($placed[$curId]) && !isset($seen[$curId])) {
                $seen[$curId] = true;
                $chain[] = $curId;
                $curId = isset($byId[$curId]['parent_id']) ? (int) $byId[$curId]['parent_id'] : 0;
            }
            for ($i = count($chain) - 1; $i >= 0; $i--) {
                $id = $chain[$i];
                $placed[$id] = true;
                $ordered[] = $byId[$id];
            }
        }

        return $ordered;
    }

    /**
     * @param array<string, mixed> $defaults
     * @return array<string, mixed>
     */
    private function resolveItemModuleMetadata(bool $isProduct, array $defaults): array
    {
        $srcMod = $isProduct ? 'products' : 'services';
        $tgtMod = $isProduct ? 'cms_products' : 'cms_services';
        $meta = $this->catalogReader->readModuleMetadata('workspace', 'cms', $srcMod, $tgtMod);

        return array_merge($meta, $defaults);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, float>    $taxRatesById
     * @param array<string, mixed> $meta
     */
    private function resolveItemTaxRate(array $row, array $taxRatesById, array $meta): float
    {
        if (isset($row['tax_rate']) && is_numeric($row['tax_rate'])) {
            return (float) $row['tax_rate'];
        }
        $taxId = (int) ($row['tax_rate_id'] ?? ($row['default_tax_rate_id'] ?? 0));
        if ($taxId > 0 && isset($taxRatesById[$taxId])) {
            return (float) $taxRatesById[$taxId];
        }

        return isset($meta['default_tax_rate']) && is_numeric($meta['default_tax_rate'])
            ? (float) $meta['default_tax_rate']
            : 0.0;
    }

    /** @param array<string, mixed> $row @param array<int, string> $taxClassesById */
    private function resolveItemTaxClass(array $row, array $taxClassesById): string
    {
        if (!empty($row['tax_class']) && is_string($row['tax_class'])) {
            return strtolower(trim($row['tax_class']));
        }
        $taxId = (int) ($row['tax_rate_id'] ?? ($row['default_tax_rate_id'] ?? 0));

        return ($taxId > 0 && isset($taxClassesById[$taxId])) ? $taxClassesById[$taxId] : 'standard';
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $meta
     */
    private function resolveItemCurrency(array $row, array $meta): string
    {
        $raw = trim((string) ($row['currency'] ?? ($meta['base_currency'] ?? '')));

        return strtoupper($raw !== '' ? $raw : $this->catalogReader->resolveBaseCurrency());
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $meta
     */
    private function resolveItemUnit(array $row, array $meta): string
    {
        $raw = trim((string) ($row['unit'] ?? ''));

        return $raw !== '' ? $raw : trim((string) ($meta['default_unit'] ?? ''));
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $row
     * @param array<string, mixed> $meta
     */
    private function appendProductLogisticsAndGpsr(array &$payload, array $row, ?string $thumb, array $meta): void
    {
        $payload['barcode'] = $row['barcode'] ?? null;
        $payload['images'] = $row['images'] ?? ($thumb !== null ? json_encode([$thumb]) : null);
        if (array_key_exists('is_featured', $row)) {
            $payload['is_featured'] = (int) $row['is_featured'];
        }
        $weight = $row['weight_gross']
            ?? ($row['weight_net'] ?? ($row['weight_kg'] ?? ($meta['default_weight_kg'] ?? null)));
        if ($weight !== null && is_numeric($weight)) {
            $payload['weight_kg'] = round((float) $weight, 3);
        }
        foreach (['length_cm', 'width_cm', 'height_cm', 'units_per_pallet'] as $dimCol) {
            if (isset($row[$dimCol]) && is_numeric($row[$dimCol])) {
                $payload[$dimCol] = $row[$dimCol];
            }
        }
        $lockerSize = strtoupper(trim((string) ($row['parcel_locker_size'] ?? '')));
        $oversizeLimit = isset($meta['oversize_weight_kg']) && is_numeric($meta['oversize_weight_kg'])
            ? (float) $meta['oversize_weight_kg']
            : null;
        if (in_array($lockerSize, ['A', 'B', 'C'], true)) {
            $payload['parcel_size'] = $lockerSize;
        } elseif (
            $lockerSize === 'NONE'
            && isset($payload['weight_kg'])
            && $oversizeLimit !== null
            && (float) $payload['weight_kg'] > $oversizeLimit
        ) {
            $payload['parcel_size'] = 'oversize';
        }
        $payload['gpsr_safety_warnings'] = $row['gpsr_safety_warnings'] ?? null;
        $payload['ce_certificate_url'] = $row['ce_certificate_url'] ?? null;
    }

    /**
     * @param array<string, mixed>  $row
     * @param array<int, int>       $supplierMap
     * @param array<int, int>       $categoryMap
     * @param array<string, string> $skuCatSlugMap
     * @param array<string, int>    $catBySlug
     * @return array{0: ?int, 1: ?int, 2: bool}
     */
    private function resolveItemLinks(
        array $row,
        string $sku,
        array $supplierMap,
        array $categoryMap,
        array $skuCatSlugMap,
        array $catBySlug,
        bool $preferLastFallback
    ): array {
        $wsSupId = isset($row['supplier_id']) ? (int) $row['supplier_id'] : 0;
        $wsCatId = isset($row['category_id']) ? (int) $row['category_id'] : 0;
        $cmsSupId = $wsSupId > 0 ? ($supplierMap[$wsSupId] ?? null) : null;
        $cmsCatId = $wsCatId > 0 ? ($categoryMap[$wsCatId] ?? null) : null;
        if ($cmsCatId === null && $sku !== '' && isset($skuCatSlugMap[$sku])) {
            $cmsCatId = $catBySlug[$skuCatSlugMap[$sku]] ?? null;
        }
        $hasExplicitCategory = $cmsCatId !== null;
        if ($cmsCatId === null && $catBySlug !== []) {
            $fallback = $preferLastFallback ? end($catBySlug) : reset($catBySlug);
            $cmsCatId = $fallback ?: null;
        }

        return [$cmsSupId, $cmsCatId, $hasExplicitCategory];
    }

    /**
     * @param array<string, mixed>  $row
     * @param array<string, string> $skuImageMap
     */
    private function resolveThumbnailUrl(array $row, string $sku, array $skuImageMap): ?string
    {
        if (isset($row['thumbnail_url']) && is_string($row['thumbnail_url']) && $row['thumbnail_url'] !== '') {
            return $row['thumbnail_url'];
        }

        return ($sku !== '' && !empty($skuImageMap[$sku]))
            ? $skuImageMap[$sku]
            : $this->extractFirstImageUrl($row['images'] ?? null);
    }

    private function extractFirstImageUrl(mixed $images): ?string
    {
        if (empty($images)) {
            return null;
        }
        $decoded = is_string($images) ? json_decode($images, true) : $images;
        $first = is_array($decoded) ? ($decoded[0] ?? null) : null;
        if (is_string($first) && $first !== '') {
            return $first;
        }

        return is_array($first) && isset($first['url']) && is_string($first['url']) && $first['url'] !== ''
            ? $first['url']
            : null;
    }
}
