<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Catalog\Domain\Model\Product;
use App\Modules\Shop\Catalog\Domain\Model\ShopService;
use App\Modules\Shop\Catalog\Infrastructure\Repository\SqlShopPdpAndComparisonRepository;
use App\Modules\Shop\Checkout\Application\Service\ShopInputSanitizer;
use App\Shared\Utils\JsonArrayHelper;
use PDO;

/**
 * Hydrates PDP 2.0 merchandising, B2B volume price tiers, multi-axis variant options,
 * CPQ customizer fields, linked `#101 KnowledgeBase` manuals, Back-in-Stock alerts,
 * service cross-sell bundles, and Recently Viewed products.
 */
final readonly class ShopPdpMerchandisingService
{
    private SqlShopPdpAndComparisonRepository $repository;

    public function __construct(
        private PDO $pdo,
        private ?ShopCatalogService $catalogService = null,
        ?SqlShopPdpAndComparisonRepository $repository = null
    ) {
        $this->repository = $repository ?? new SqlShopPdpAndComparisonRepository($pdo);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function loadVolumePriceTiers(int $productId): array
    {
        return $this->repository->fetchVolumePriceTiers($productId);
    }

    /**
     * @return list<array{name: string, value: string}>
     */
    public function loadProductAttributes(int $productId): array
    {
        $rows = $this->repository->fetchProductAttributesByProductIds([$productId]);
        $specs = [];
        foreach ($rows as $row) {
            $name = trim((string) ($row['attribute_name'] ?? ''));
            $vals = [];
            foreach (JsonArrayHelper::decode((string) ($row['options_json'] ?? '[]')) as $item) {
                $val = is_scalar($item) ? trim((string) $item) : '';
                if ($val !== '') {
                    $vals[] = $val;
                }
            }
            if ($name !== '' && $vals !== []) {
                $specs[] = ['name' => $name, 'value' => implode(', ', $vals)];
            }
        }

        return $specs;
    }

    /**
     * @return list<array{code: string, label: string, type: string, required: bool}>
     */
    public function loadCpqFields(int $productId): array
    {
        $raw = $this->repository->fetchProductCpqSchemaJson($productId);
        if ($raw === '') {
            return [];
        }

        $fields = [];
        foreach (JsonArrayHelper::decode($raw) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $code = preg_replace('/[^a-z0-9_-]/i', '', (string) ($entry['code'] ?? '')) ?? '';
            $label = trim((string) ($entry['label'] ?? $code));
            if ($code !== '' && $label !== '') {
                $fields[] = [
                    'code'     => $code,
                    'label'    => $label,
                    'type'     => in_array(($entry['type'] ?? 'text'), ['text', 'number', 'file'], true)
                        ? (string) $entry['type']
                        : 'text',
                    'required' => !empty($entry['required']),
                ];
            }
        }

        return $fields;
    }

    /**
     * Resolves linked technical guides & manuals from Tier 4 `s_mod_kb_articles_records` mirror.
     *
     * @return list<array<string, mixed>>
     */
    public function loadLinkedKnowledgeBaseArticles(?int $crmProductId, ?int $shopProductId = null): array
    {
        if (($crmProductId === null || $crmProductId <= 0) && ($shopProductId === null || $shopProductId <= 0)) {
            return [];
        }

        return $this->repository->fetchLinkedKnowledgeBaseArticles($crmProductId, $shopProductId);
    }

    /**
     * Extracts multi-axis variant options (`AxisName => ['Val1', 'Val2']`) from hydrated variants.
     *
     * @return array<string, list<string>>
     */
    public function resolveVariantAxes(Product $product): array
    {
        $axes = [];
        foreach ($product->variants as $variant) {
            foreach ($variant->attributes as $axis => $val) {
                $axisName = trim((string) $axis);
                $optVal = trim((string) $val);
                if ($axisName !== '' && $optVal !== '' && !in_array($optVal, $axes[$axisName] ?? [], true)) {
                    $axes[$axisName][] = $optVal;
                }
            }
        }

        return $axes;
    }

    /**
     * @return list<ShopService>
     */
    public function loadBundleServices(Product $product): array
    {
        if ($this->catalogService === null) {
            return [];
        }
        $services = $product->categoryId !== null
            ? $this->catalogService->getCategoryServices($product->categoryId, 2)
            : [];
        if ($services === []) {
            $services = $this->catalogService->getAllServices(2);
        }

        return array_slice($services, 0, 2);
    }

    /**
     * Subscribes a customer email to a Back-in-Stock notification when boolean `is_for_sale` becomes `1`.
     */
    public function subscribeBackInStockAlert(
        int $productId,
        string $rawEmail,
        ?int $variantId = null,
        string $locale = 'pl'
    ): bool {
        if ($productId <= 0) {
            return false;
        }
        $email = ShopInputSanitizer::sanitizeEmail($rawEmail);
        $lang = substr(strtolower(trim($locale)) ?: 'pl', 0, 12);

        return $this->repository->upsertBackInStockAlert($productId, $email, $variantId, $lang);
    }

    /**
     * @param array<string, mixed>|null $visitorContext
     * @param list<\App\Modules\Shop\Catalog\Domain\Model\Category>|null $allCategories
     * @return array{products: list<Product>, cookie_value: string}
     */
    public function resolveRecentlyViewed(
        string $rawCookie,
        int $currentProductId,
        ?\App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy $viewAccessPolicy = null,
        ?array $visitorContext = null,
        ?array $allCategories = null
    ): array {
        \App\Modules\Shop\Application\Service\StorefrontDashboardAnalyticsService::fromPdo($this->pdo)
            ->recordEvent('pdp_views');
        $ids = [];
        foreach (explode(',', $rawCookie) as $part) {
            $id = (int) trim($part);
            if ($id > 0 && $id !== $currentProductId && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        $policy = $viewAccessPolicy ?? new \App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy();
        $visitor = $visitorContext ?? ['is_authenticated' => false, 'user_id' => null];
        $products = [];
        $accessibleIds = [];
        if ($this->catalogService !== null) {
            $categories = $allCategories ?? $this->catalogService->getAllCategories();
            foreach (array_slice($ids, 0, 8) as $id) {
                $prod = $this->catalogService->getProduct($id);
                if (
                    $prod !== null
                    && $this->catalogService->isCategoryIdAccessible($prod->categoryId, $categories, $policy, $visitor)
                ) {
                    $accessibleIds[] = $id;
                    if (count($products) < 4) {
                        $products[] = $prod;
                    }
                }
            }
        }
        $updatedIds = array_slice(array_merge([$currentProductId], $accessibleIds), 0, 8);

        return ['products' => $products, 'cookie_value' => implode(',', $updatedIds)];
    }
}
