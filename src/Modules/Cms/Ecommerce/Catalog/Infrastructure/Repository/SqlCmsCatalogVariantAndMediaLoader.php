<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\ProductVariant;
use PDO;

/**
 * Batch PDO loader for storefront product variants and product media galleries,
 * resolving table prefixes dynamically from the active tier context.
 */
final readonly class SqlCmsCatalogVariantAndMediaLoader
{
    private string $tablePrefix;

    public function __construct(?string $tablePrefix = null)
    {
        $this->tablePrefix = $tablePrefix ?? CmsTierContext::prefix();
    }

    /**
     * @param list<int> $productIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function loadMediaBatch(array $productIds, PDO $pdo): array
    {
        $mediaTable = $this->tablePrefix . 'mod_product_media_records';
        if ($productIds === [] || SqlTableSchemaHelper::getTableColumns($pdo, $mediaTable) === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($productIds), '?'));
        $stmt = $pdo->prepare(
            'SELECT `product_id`, `original_url`, `thumbnail_url`, `webp_url`, `alt_text`, `is_primary` '
            . "FROM `{$mediaTable}` WHERE `product_id` IN ({$placeholders}) "
            . 'ORDER BY `is_primary` DESC, `sort_order` ASC, `id` ASC'
        );
        $stmt->execute($productIds);
        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $url = (string) ($row['webp_url'] ?: $row['original_url']);
            $grouped[(int) $row['product_id']][] = [
                'url'       => $url,
                'thumb_url' => (string) ($row['thumbnail_url'] ?: $url),
                'alt'       => (string) ($row['alt_text'] ?? ''),
            ];
        }

        return $grouped;
    }

    /**
     * @param list<int> $productIds
     * @return array<int, list<ProductVariant>>
     */
    public function loadVariantsBatch(array $productIds, PDO $pdo): array
    {
        $variantsTable = $this->tablePrefix . 'mod_product_variants_records';
        if ($productIds === [] || SqlTableSchemaHelper::getTableColumns($pdo, $variantsTable) === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($productIds), '?'));
        $stmt = $pdo->prepare(
            'SELECT `id`, `product_id`, `variant_sku`, `variant_name`, `attributes_json`, '
            . '`price_override_gross`, `price_override_net`, `stock_quantity`, `weight_kg`, '
            . '`barcode`, `thumbnail_url`, `special_access` '
            . "FROM `{$variantsTable}` WHERE `product_id` IN ({$placeholders}) "
            . 'AND `special_access` = 1 ORDER BY `id` ASC'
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
            isActive: ((int) ($row['special_access'] ?? 1)) === 1
        );
    }
}
