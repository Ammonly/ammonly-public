<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Infrastructure\Hydrator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Shop\Catalog\Domain\Model\Category;
use App\Modules\Shop\Catalog\Domain\Model\Product;
use App\Modules\Shop\Catalog\Domain\Model\ProductVariant;
use App\Modules\Shop\Catalog\Domain\Model\ShopService;
use App\Modules\Shop\Catalog\Domain\Model\ShopSupplier;
use DateTimeImmutable;
use PDO;

/** Hydrates PDO database result rows into domain entity aggregates for the storefront catalog. */
final class ShopCatalogHydrator
{
    /** @param array<string, mixed> $row */
    public function hydrateProduct(array $row, bool $loadVariants, PDO $pdo): Product
    {
        $id = (int) $row['id'];
        $variants = $loadVariants && !empty($row['has_variants']) ? $this->loadVariants($id, $pdo) : [];
        $images = $loadVariants ? $this->loadProductMediaOrFallback($id, $row['images'] ?? null, $pdo)
            : $this->parseJsonArray($row['images'] ?? null);

        return $this->buildProductEntity($row, $variants, $images);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<Product>
     */
    public function hydrateProductsBatch(array $rows, PDO $pdo): array
    {
        if ($rows === []) {
            return [];
        }
        $allIds = array_values(array_filter(array_map(static fn(array $r): int => (int) ($r['id'] ?? 0), $rows)));
        $variantIds = array_values(array_filter(array_map(
            static fn(array $r): int => !empty($r['has_variants']) ? (int) ($r['id'] ?? 0) : 0,
            $rows
        )));
        $variantsMap = $variantIds !== [] ? $this->loadVariantsBatch($variantIds, $pdo) : [];
        $mediaMap = $allIds !== [] ? $this->loadMediaBatch($allIds, $pdo) : [];

        return array_map(
            fn(array $row): Product => $this->buildProductEntity(
                $row,
                $variantsMap[(int) $row['id']] ?? [],
                $mediaMap[(int) $row['id']] ?? $this->parseJsonArray($row['images'] ?? null)
            ),
            $rows
        );
    }

    /**
     * @param array<string, mixed>        $row
     * @param list<ProductVariant>        $variants
     * @param list<array<string, mixed>>  $images
     */
    private function buildProductEntity(array $row, array $variants, array $images): Product
    {
        $taxRate = (float) ($row['tax_rate'] ?? 0.00);
        [$gross, $net] = $this->resolveGrossAndNetPrices(
            (float) ($row['sales_price_gross'] ?? 0.0),
            (float) ($row['sales_price_net'] ?? 0.0),
            $taxRate
        );

        return new Product(
            id: (int) $row['id'],
            productName: (string) $row['product_name'],
            slug: (string) $row['slug'],
            salesPriceGross: $gross,
            salesPriceNet: $net,
            taxRate: $taxRate,
            currency: (string) ($row['currency'] ?? 'EUR'),
            unit: (string) ($row['unit'] ?? 'pcs'),
            isForSale: (bool) ($row['is_for_sale'] ?? 1),
            categoryId: $this->nullableInt($row['category_id'] ?? null),
            saleStartDate: $this->parseDateTime($row['sale_start_date'] ?? null),
            saleEndDate: $this->parseDateTime($row['sale_end_date'] ?? null),
            sku: $this->nullableString($row['sku'] ?? null),
            barcode: $this->nullableString($row['barcode'] ?? null),
            thumbnailUrl: $this->nullableString($row['thumbnail_url'] ?? null),
            images: $images,
            shortDescription: $this->nullableString($row['short_description'] ?? null),
            fullDescription: $this->sanitizeDescription($row['full_description'] ?? null),
            hasVariants: (bool) ($row['has_variants'] ?? 0),
            stockQuantity: (int) ($row['stock_quantity'] ?? 0),
            isFeatured: (bool) ($row['is_featured'] ?? 0),
            specialAccess: (int) ($row['special_access'] ?? 1),
            crmProductId: $this->nullableInt($row['crm_product_id'] ?? null),
            variants: $variants,
            supplierId: $this->nullableInt($row['supplier_id'] ?? null),
            supplierName: $this->nullableString($row['supplier_name'] ?? null),
            supplierLogoUrl: $this->nullableString($row['supplier_logo_url'] ?? null),
            supplierSlug: $this->nullableString($row['supplier_slug'] ?? null),
            brandName: $this->firstNonEmptyString($row, ['brand_name', 'supplier_name', 'manufacturer']),
            googleProductCategory: $this->firstNonEmptyString(
                $row,
                ['google_product_category', 'category_google_product_category']
            )
        );
    }

    private function parseDateTime(mixed $value): ?DateTimeImmutable
    {
        return !empty($value) ? new DateTimeImmutable((string) $value) : null;
    }

    /** @return list<array<string, mixed>> */
    private function loadProductMediaOrFallback(int $productId, mixed $rawImagesJson, PDO $pdo): array
    {
        $batch = $this->loadMediaBatch([$productId], $pdo);

        /** @var list<array<string, mixed>> */
        return $batch[$productId] ?? $this->parseJsonArray($rawImagesJson);
    }

    /**
     * @param list<int> $productIds
     * @return array<int, list<array<string, mixed>>>
     */
    private function loadMediaBatch(array $productIds, PDO $pdo): array
    {
        if (SqlTableSchemaHelper::getTableColumns($pdo, 's_mod_product_media_records') === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($productIds), '?'));
        $stmt = $pdo->prepare(
            'SELECT `product_id`, `original_url`, `thumbnail_url`, `webp_url`, `alt_text`, `is_primary` '
            . "FROM `s_mod_product_media_records` WHERE `product_id` IN ({$placeholders}) "
            . 'ORDER BY `is_primary` DESC, `sort_order` ASC, `id` ASC'
        );
        $stmt->execute($productIds);
        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $url = (string) ($r['webp_url'] ?: $r['original_url']);
            $grouped[(int) $r['product_id']][] = [
                'url'       => $url,
                'thumb_url' => (string) ($r['thumbnail_url'] ?: $url),
                'alt'       => (string) ($r['alt_text'] ?? ''),
            ];
        }

        return $grouped;
    }

    /** @return array<mixed> */
    private function parseJsonArray(mixed $value): array
    {
        $decoded = !empty($value) ? json_decode((string) $value, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    private function nullableInt(mixed $val): ?int { return $val !== null ? (int) $val : null; }
    private function nullableString(mixed $val): ?string { return $val !== null ? (string) $val : null; }

    private function sanitizeDescription(mixed $val): ?string
    {
        return $val !== null
            ? \App\Core\Security\Sanitizer\HtmlSanitizerService::sanitizeRichText((string) $val)
            : null;
    }

    /** @return list<ProductVariant> */
    public function loadVariants(int $productId, PDO $pdo): array
    {
        return $this->loadVariantsBatch([$productId], $pdo)[$productId] ?? [];
    }

    /**
     * @param list<int> $productIds
     * @return array<int, list<ProductVariant>>
     */
    private function loadVariantsBatch(array $productIds, PDO $pdo): array
    {
        if (SqlTableSchemaHelper::getTableColumns($pdo, 's_mod_product_variants_records') === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($productIds), '?'));
        $stmt = $pdo->prepare(
            'SELECT `id`, `product_id`, `variant_sku`, `variant_name`, `attributes_json`, '
            . '`price_override_gross`, `price_override_net`, `stock_quantity`, `weight_kg`, '
            . '`barcode`, `thumbnail_url`, `is_active` '
            . "FROM `s_mod_product_variants_records` WHERE `product_id` IN ({$placeholders}) "
            . 'AND `is_active` = 1 ORDER BY `id` ASC'
        );
        $stmt->execute($productIds);
        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $variant = $this->mapVariantRow($row);
            $grouped[$variant->productId][] = $variant;
        }

        return $grouped;
    }

    /** @param array<string, mixed> $row */
    private function mapVariantRow(array $row): ProductVariant
    {
        $rawAttrs = !empty($row['attributes_json']) ? json_decode((string) $row['attributes_json'], true) : [];

        return new ProductVariant(
            id: (int) $row['id'],
            productId: (int) $row['product_id'],
            variantSku: (string) $row['variant_sku'],
            variantName: (string) $row['variant_name'],
            attributes: is_array($rawAttrs) ? $rawAttrs : [],
            priceOverrideGross: isset($row['price_override_gross']) ? (float) $row['price_override_gross'] : null,
            priceOverrideNet: isset($row['price_override_net']) ? (float) $row['price_override_net'] : null,
            stockQuantity: (int) ($row['stock_quantity'] ?? 0),
            weightKg: isset($row['weight_kg']) ? (float) $row['weight_kg'] : null,
            barcode: isset($row['barcode']) ? (string) $row['barcode'] : null,
            thumbnailUrl: isset($row['thumbnail_url']) ? (string) $row['thumbnail_url'] : null,
            isActive: (bool) ($row['is_active'] ?? 1)
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public function hydrateService(array $row): ShopService
    {
        $startDate = !empty($row['sale_start_date'])
            ? new DateTimeImmutable((string) $row['sale_start_date'])
            : null;
        $endDate = !empty($row['sale_end_date'])
            ? new DateTimeImmutable((string) $row['sale_end_date'])
            : null;
        $taxRate = (float) ($row['tax_rate'] ?? 0.00);
        [$gross, $net] = $this->resolveGrossAndNetPrices(
            (float) ($row['sales_price_gross'] ?? 0.0),
            (float) ($row['sales_price_net'] ?? 0.0),
            $taxRate
        );

        return new ShopService(
            id: (int) $row['id'],
            serviceName: (string) $row['service_name'],
            slug: (string) $row['slug'],
            salesPriceGross: $gross,
            salesPriceNet: $net,
            taxRate: $taxRate,
            currency: (string) ($row['currency'] ?? 'EUR'),
            unit: (string) ($row['unit'] ?? 'h'),
            isForSale: (bool) ($row['is_for_sale'] ?? 1),
            categoryId: !empty($row['category_id']) ? (int) $row['category_id'] : null,
            saleStartDate: $startDate,
            saleEndDate: $endDate,
            sku: !empty($row['sku']) ? (string) $row['sku'] : null,
            thumbnailUrl: !empty($row['thumbnail_url']) ? (string) $row['thumbnail_url'] : null,
            shortDescription: !empty($row['short_description']) ? (string) $row['short_description'] : null,
            fullDescription: !empty($row['full_description'])
                ? \App\Core\Security\Sanitizer\HtmlSanitizerService::sanitizeRichText((string) $row['full_description'])
                : null,
            specialAccess: (int) ($row['special_access'] ?? 1),
            crmServiceId: !empty($row['crm_service_id']) ? (int) $row['crm_service_id'] : null,
            supplierId: isset($row['supplier_id']) ? (int) $row['supplier_id'] : null,
            supplierName: isset($row['supplier_name']) ? (string) $row['supplier_name'] : null,
            supplierLogoUrl: isset($row['supplier_logo_url']) ? (string) $row['supplier_logo_url'] : null,
            supplierSlug: isset($row['supplier_slug']) ? (string) $row['supplier_slug'] : null,
            brandName: $this->firstNonEmptyString($row, ['brand_name', 'supplier_name', 'manufacturer']),
            googleProductCategory: $this->firstNonEmptyString(
                $row,
                ['google_product_category', 'category_google_product_category']
            )
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public function hydrateCategory(array $row): Category
    {
        return new Category(
            id: (int) $row['id'],
            categoryName: (string) $row['category_name'],
            slug: (string) $row['slug'],
            parentId: $this->positiveIntOrNull($row['parent_id'] ?? null),
            description: isset($row['description']) ? (string) $row['description'] : null,
            imageUrl: isset($row['image_url']) ? (string) $row['image_url'] : null,
            sortOrder: (int) ($row['sort_order'] ?? 0),
            isActive: (bool) ($row['is_active'] ?? 1),
            children: [],
            productsCount: (int) ($row['products_count'] ?? 0),
            servicesCount: (int) ($row['services_count'] ?? 0),
            level: max(1, (int) ($row['level'] ?? 1)),
            lft: (int) ($row['lft'] ?? 0),
            rgt: (int) ($row['rgt'] ?? 0),
            path: $this->nonEmptyString($row, 'path'),
            languageCode: $this->nonEmptyString($row, 'language_code') ?? '*',
            associationKey: $this->nonEmptyString($row, 'association_key'),
            templateId: $this->positiveIntOrNull($row['template_id'] ?? null),
            viewAccess: $this->nonEmptyString($row, 'view_access') ?? 'guest',
            metaTitle: $this->nonEmptyString($row, 'meta_title'),
            metaDescription: $this->nonEmptyString($row, 'meta_description'),
            headingTag: $this->allowedChoice($row, 'heading_tag', ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], 'h1'),
            itemHeadingTag: $this->allowedChoice($row, 'item_heading_tag', ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], 'h2'),
            descriptionPosition: $this->allowedChoice(
                $row, 'description_position', ['above', 'below', 'hidden'], 'above'
            ),
            leadItemsCount: max(0, (int) ($row['lead_items_count'] ?? 0)),
            columnsCount: max(1, min(4, (int) ($row['columns_count'] ?? 2))),
            showSubcategories: !isset($row['show_subcategories']) || (bool) $row['show_subcategories'],
            sidebarPosition: $this->allowedChoice(
                $row, 'sidebar_position', ['default', 'left', 'right', 'both', 'none'], 'default'
            ),
            imageAlt: $this->nonEmptyString($row, 'image_alt'),
            metaRobots: $this->nonEmptyString($row, 'meta_robots') ?? 'index, follow',
            canonicalUrl: $this->nonEmptyString($row, 'canonical_url'),
            categoryScope: $this->nonEmptyString($row, 'category_scope') ?? 'both',
            defaultSortMode: $this->nonEmptyString($row, 'default_sort_mode') ?? 'manual_order',
            owner: $this->nullableInt($row['owner'] ?? null),
            coOwners: $this->nullableString($row['co_owners'] ?? null),
            specialAccess: (int) ($row['special_access'] ?? 1),
            googleProductCategory: $this->nonEmptyString($row, 'google_product_category'),
            articlesCount: (int) ($row['articles_count'] ?? 0),
            updatedAt: $this->nonEmptyString($row, 'updated_at'),
            iconClass: $this->nonEmptyString($row, 'icon_class')
        );
    }

    /** @param array<string, mixed> $row @param list<string> $keys */
    private function firstNonEmptyString(array $row, array $keys): ?string
    {
        foreach ($keys as $key) {
            $val = $this->nonEmptyString($row, $key);
            if ($val !== null) {
                return $val;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $row */
    private function nonEmptyString(array $row, string $key): ?string
    {
        $val = isset($row[$key]) ? trim((string) $row[$key]) : '';
        return $val !== '' ? $val : null;
    }

    /** @param array<string, mixed> $row @param list<string> $allowed */
    private function allowedChoice(array $row, string $key, array $allowed, string $default): string
    {
        $val = isset($row[$key]) ? strtolower(trim((string) $row[$key])) : '';
        return in_array($val, $allowed, true) ? $val : $default;
    }

    private function positiveIntOrNull(mixed $value): ?int
    {
        $intVal = (int) ($value ?? 0);
        return $intVal > 0 ? $intVal : null;
    }

    /** @return array{0: float, 1: float} */
    private function resolveGrossAndNetPrices(float $gross, float $net, float $taxRate): array
    {
        $safeRate = max(0.0, $taxRate);
        if ($gross <= 0.0 && $net > 0.0) {
            return [round($net * (1.0 + ($safeRate / 100.0)), 2), round($net, 2)];
        }
        if ($net <= 0.0 && $gross > 0.0) {
            $derivedNet = $safeRate > 0.0 ? round($gross / (1.0 + ($safeRate / 100.0)), 2) : round($gross, 2);

            return [round($gross, 2), $derivedNet];
        }

        return [$gross, $net];
    }

    /** @param array<string, mixed> $row */
    public function hydrateSupplier(array $row): ShopSupplier
    {
        return new ShopSupplier(
            id: (int) $row['id'],
            name: (string) $row['name'],
            slug: (string) $row['slug'],
            logoUrl: isset($row['logo_url']) ? (string) $row['logo_url'] : null,
            website: isset($row['website']) ? (string) $row['website'] : null,
            description: isset($row['description']) ? (string) $row['description'] : null,
            isPublic: (bool) ($row['is_public'] ?? 1),
            sortOrder: (int) ($row['sort_order'] ?? 0),
            crmSupplierId: isset($row['crm_supplier_id']) ? (int) $row['crm_supplier_id'] : null,
            productsCount: (int) ($row['products_count'] ?? 0),
            servicesCount: (int) ($row['services_count'] ?? 0)
        );
    }
}
