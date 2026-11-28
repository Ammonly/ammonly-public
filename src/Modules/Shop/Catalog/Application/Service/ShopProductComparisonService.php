<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Modules\Shop\Catalog\Domain\Model\Product;
use App\Modules\Shop\Catalog\Infrastructure\Repository\SqlShopPdpAndComparisonRepository;
use App\Shared\Utils\JsonArrayHelper;
use PDO;

/**
 * Side-by-side product comparison service (`/shop/compare`, up to 4 products) hydrating
 * dynamic specifications from `s_mod_product_attributes_records` in a single batch query.
 */
final readonly class ShopProductComparisonService
{
    public const int MAX_COMPARE_ITEMS = 4;
    private ?SqlShopPdpAndComparisonRepository $repository;

    public function __construct(
        private ShopCatalogService $catalogService,
        ?PDO $pdo = null,
        private StorefrontViewAccessPolicy $accessPolicy = new StorefrontViewAccessPolicy(),
        ?SqlShopPdpAndComparisonRepository $repository = null
    ) {
        $this->repository = $repository ?? ($pdo !== null ? new SqlShopPdpAndComparisonRepository($pdo) : null);
    }

    /**
     * Parses comma-separated IDs from query or cookie into up to 4 distinct positive product IDs.
     *
     * @return list<int>
     */
    public static function parseIds(string $rawIds): array
    {
        $ids = [];
        foreach (explode(',', $rawIds) as $part) {
            $id = (int) trim($part);
            if ($id > 0 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
            if (count($ids) >= self::MAX_COMPARE_ITEMS) {
                break;
            }
        }

        return $ids;
    }

    /**
     * Toggles a product ID inside the comparison list (adding if absent, removing if present).
     *
     * @param list<int> $currentIds
     * @return list<int>
     */
    public static function toggleId(array $currentIds, int $productId): array
    {
        if ($productId <= 0) {
            return array_slice($currentIds, 0, self::MAX_COMPARE_ITEMS);
        }
        if (in_array($productId, $currentIds, true)) {
            return array_values(array_filter($currentIds, static fn(int $id): bool => $id !== $productId));
        }
        $updated = array_merge($currentIds, [$productId]);

        return array_slice(array_values(array_unique($updated)), -self::MAX_COMPARE_ITEMS);
    }

    /**
     * Builds full comparison matrix for accessible products and union of all dynamic attribute rows.
     *
     * @param list<int>            $productIds
     * @param array<string, mixed> $visitorContext
     * @return array{products: list<Product>, attribute_rows: list<array{label: string, values: array<int, string>}>}
     */
    public function buildComparisonMatrix(array $productIds, array $visitorContext = []): array
    {
        $positiveIds = array_filter($productIds, static fn(int $i): bool => $i > 0);
        $ids = array_slice(array_values(array_unique($positiveIds)), 0, self::MAX_COMPARE_ITEMS);
        if ($ids === []) {
            return ['products' => [], 'attribute_rows' => []];
        }

        $allCategories = $this->catalogService->getAllCategories();
        $products = [];
        foreach ($ids as $id) {
            $prod = $this->catalogService->getProduct($id);
            if (
                $prod !== null
                && $this->catalogService->isCategoryIdAccessible(
                    $prod->categoryId,
                    $allCategories,
                    $this->accessPolicy,
                    $visitorContext
                )
            ) {
                $products[] = $prod;
            }
        }
        if ($products === []) {
            return ['products' => [], 'attribute_rows' => []];
        }

        return [
            'products'       => $products,
            'attribute_rows' => $this->loadAttributeRowsForProducts($products),
        ];
    }

    /**
     * @param list<Product> $products
     * @return list<array{label: string, values: array<int, string>}>
     */
    private function loadAttributeRowsForProducts(array $products): array
    {
        if ($this->repository === null) {
            return [];
        }
        $prodIds = array_map(static fn(Product $p): int => $p->id, $products);
        $attrRows = $this->repository->fetchProductAttributesByProductIds($prodIds);

        $matrix = [];
        foreach ($attrRows as $row) {
            $label = trim((string) ($row['attribute_name'] ?? ''));
            if ($label !== '') {
                $matrix[$label][(int) $row['product_id']] = $this->formatAttributeOptionsJson(
                    (string) ($row['options_json'] ?? '[]')
                );
            }
        }

        $rows = [];
        foreach ($matrix as $label => $byProd) {
            $values = [];
            foreach ($products as $p) {
                $values[$p->id] = $byProd[$p->id] ?? '-';
            }
            $rows[] = ['label' => $label, 'values' => $values];
        }

        return $rows;
    }

    private function formatAttributeOptionsJson(string $rawJson): string
    {
        $opts = [];
        foreach (JsonArrayHelper::decode($rawJson) as $o) {
            $v = is_array($o) ? trim((string) ($o['value'] ?? $o['label'] ?? '')) : trim((string) $o);
            if ($v !== '') {
                $opts[] = $v;
            }
        }

        return implode(', ', $opts);
    }
}
