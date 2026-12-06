<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Application\Service\StorefrontCurrencyService;
use App\Modules\Shop\Catalog\Infrastructure\Repository\SqlShopSearchDocumentIndexRepository;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontLayoutRepository;
use DateTimeImmutable;
use PDO;

/**
 * Maintains the normalized SmartSearch 2.0 index (`s_mod_search_documents`) across products,
 * services, categories, and CMS articles using `#8` `shop.search_boost_*` weights and `#87` base currency.
 */
final readonly class ShopSearchDocumentIndexerService
{
    private const string SQL_DATE_FMT = 'Y-m-d';
    private SqlShopSearchDocumentIndexRepository $repository;

    public function __construct(
        ?SqlShopSearchDocumentIndexRepository $repository = null,
        private ?StorefrontConfigService $configService = null
    ) {
        $this->repository = $repository ?? new SqlShopSearchDocumentIndexRepository();
    }

    /**
     * Rebuilds `<prefix>mod_search_documents` for active storefront entities.
     */
    public function rebuildIndex(PDO $pdo, ?string $tablePrefix = null): int
    {
        $prefix = $this->sanitizePrefix($tablePrefix);
        if (!$this->repository->isSearchDocumentTableAvailable($pdo, $prefix)) {
            return 0;
        }
        $cfg = $this->configService ?? new StorefrontConfigService(new SqlStorefrontLayoutRepository($pdo, $prefix));
        $baseCurrency = (new StorefrontCurrencyService($pdo, $cfg))->resolveBaseCurrencyCode();
        $today = (new DateTimeImmutable())->format(self::SQL_DATE_FMT);
        $variantTokens = $this->repository->fetchActiveVariantTokensByProduct($pdo, $prefix);

        $documents = [];
        foreach ($this->repository->fetchActiveProductsWithBrand($pdo, $prefix) as $r) {
            $pid = (int) $r['id'];
            $documents[] = $this->buildProductInsertParams($r, $variantTokens[$pid] ?? '', $today, $cfg, $baseCurrency);
        }
        foreach ($this->repository->fetchActiveServices($pdo, $prefix) as $r) {
            $documents[] = $this->buildServiceInsertParams($r, $today, $cfg, $baseCurrency);
        }
        foreach ($this->repository->fetchActiveCategories($pdo, $prefix) as $r) {
            $documents[] = $this->buildCategoryInsertParams($r, $cfg, $baseCurrency);
        }
        foreach ($this->repository->fetchActiveArticles($pdo, $prefix) as $r) {
            $documents[] = $this->buildArticleInsertParams($r, $cfg, $baseCurrency);
        }

        return $this->repository->replaceAllDocuments($pdo, $prefix, $documents);
    }

    /**
     * Marks pending `s_mod_stock_alerts_records` (`is_notified = 0`) as notified when products return to sale.
     *
     * @param list<int> $restockedProductIds
     * @return list<array{id: int, product_id: int, variant_id: ?int, email: string}>
     */
    public function markAndCollectRestockedAlerts(
        PDO $pdo,
        array $restockedProductIds,
        ?string $prefix = null
    ): array {
        $cleanIds = array_values(array_unique(array_filter($restockedProductIds, static fn(int $id): bool => $id > 0)));
        if ($cleanIds === []) {
            return [];
        }

        return $this->repository->markAndFetchPendingStockAlerts($pdo, $this->sanitizePrefix($prefix), $cleanIds);
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function buildProductInsertParams(
        array $r, string $variantTokens, string $today, StorefrontConfigService $cfg, string $baseCurrency
    ): array {
        $sku = isset($r['sku']) ? (string) $r['sku'] : '';
        $rawBag = implode(' ', array_filter([
            (string) $r['product_name'], $sku, (string) ($r['barcode'] ?? ''),
            (string) ($r['brand_name'] ?? ''), (string) ($r['short_description'] ?? ''), $variantTokens,
        ]));
        $boost = !empty($r['is_featured']) ? $cfg->searchBoostWeight('featured') : $cfg->searchBoostWeight('product');

        return [
            ':et'   => 'product',
            ':eid'  => (int) $r['id'],
            ':lang' => '*',
            ':cat'  => isset($r['category_id']) ? (int) $r['category_id'] : null,
            ':tit'  => mb_substr((string) $r['product_name'], 0, 255),
            ':slg'  => mb_substr((string) $r['slug'], 0, 255),
            ':sum'  => $r['short_description'] ?? null,
            ':norm' => $this->buildNormalizedSearchBlob($rawBag, $sku),
            ':sku'  => $sku !== '' ? substr($sku, 0, 64) : null,
            ':bar'  => isset($r['barcode']) ? substr((string) $r['barcode'], 0, 64) : null,
            ':brd'  => isset($r['brand_name']) ? mb_substr((string) $r['brand_name'], 0, 255) : null,
            ':thm'  => $r['thumbnail_url'] ?? null,
            ':prc'  => (float) ($r['sales_price_gross'] ?? 0.0),
            ':cur'  => !empty($r['currency']) ? (string) $r['currency'] : $baseCurrency,
            ':avl'  => $this->isRowWithinSaleWindow($r, $today) ? 1 : 0,
            ':bst'  => $boost,
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function buildServiceInsertParams(
        array $r, string $today, StorefrontConfigService $cfg, string $baseCurrency
    ): array {
        $bag = implode(' ', array_filter([
            (string) $r['service_name'], (string) ($r['sku'] ?? ''), (string) ($r['short_description'] ?? ''),
        ]));

        return [
            ':et'   => 'service',
            ':eid'  => (int) $r['id'],
            ':lang' => '*',
            ':cat'  => isset($r['category_id']) ? (int) $r['category_id'] : null,
            ':tit'  => mb_substr((string) $r['service_name'], 0, 255),
            ':slg'  => mb_substr((string) $r['slug'], 0, 255),
            ':sum'  => $r['short_description'] ?? null,
            ':norm' => $this->buildNormalizedSearchBlob($bag, (string) ($r['sku'] ?? '')),
            ':sku'  => isset($r['sku']) ? substr((string) $r['sku'], 0, 64) : null,
            ':bar'  => null,
            ':brd'  => null,
            ':thm'  => $r['thumbnail_url'] ?? null,
            ':prc'  => (float) ($r['sales_price_gross'] ?? 0.0),
            ':cur'  => !empty($r['currency']) ? (string) $r['currency'] : $baseCurrency,
            ':avl'  => $this->isRowWithinSaleWindow($r, $today) ? 1 : 0,
            ':bst'  => $cfg->searchBoostWeight('service'),
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function buildCategoryInsertParams(array $r, StorefrontConfigService $cfg, string $baseCurrency): array
    {
        $bag = ((string) $r['category_name']) . ' ' . ((string) ($r['description'] ?? ''));

        return [
            ':et'   => 'category',
            ':eid'  => (int) $r['id'],
            ':lang' => (string) ($r['language_code'] ?? '*'),
            ':cat'  => (int) $r['id'],
            ':tit'  => mb_substr((string) $r['category_name'], 0, 255),
            ':slg'  => mb_substr((string) $r['slug'], 0, 255),
            ':sum'  => $r['description'] ?? null,
            ':norm' => $this->buildNormalizedSearchBlob($bag, ''),
            ':sku'  => null,
            ':bar'  => null,
            ':brd'  => null,
            ':thm'  => null,
            ':prc'  => null,
            ':cur'  => $baseCurrency,
            ':avl'  => 1,
            ':bst'  => $cfg->searchBoostWeight('category'),
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function buildArticleInsertParams(array $r, StorefrontConfigService $cfg, string $baseCurrency): array
    {
        $bag = ((string) $r['title']) . ' ' . ((string) ($r['excerpt'] ?? ''));

        return [
            ':et'   => 'article',
            ':eid'  => (int) $r['id'],
            ':lang' => (string) ($r['language_code'] ?? '*'),
            ':cat'  => isset($r['category_id']) ? (int) $r['category_id'] : null,
            ':tit'  => mb_substr((string) $r['title'], 0, 255),
            ':slg'  => mb_substr((string) $r['slug'], 0, 255),
            ':sum'  => $r['excerpt'] ?? null,
            ':norm' => $this->buildNormalizedSearchBlob($bag, ''),
            ':sku'  => null,
            ':bar'  => null,
            ':brd'  => null,
            ':thm'  => null,
            ':prc'  => null,
            ':cur'  => $baseCurrency,
            ':avl'  => 1,
            ':bst'  => $cfg->searchBoostWeight('article'),
        ];
    }

    /** @param array<string, mixed> $r */
    private function isRowWithinSaleWindow(array $r, string $today): bool
    {
        if (empty($r['is_for_sale'])) {
            return false;
        }
        $start = trim((string) ($r['sale_start_date'] ?? ''));
        $end = trim((string) ($r['sale_end_date'] ?? ''));

        return ($start === '' || $start <= $today) && ($end === '' || $end >= $today);
    }

    private function buildNormalizedSearchBlob(string $rawBag, string $sku): string
    {
        $folded = ShopSearchNormalizer::foldDiacritics($rawBag);
        $skuNorm = strtolower(ShopSearchNormalizer::normalizeSkuToken($sku));
        $trigrams = implode(' ', ShopSearchNormalizer::buildTrigrams($folded));

        return trim($folded . ' ' . $skuNorm . ' ' . $trigrams);
    }

    private function sanitizePrefix(?string $raw): string
    {
        $defaultPrefix = AppTier::shop()->prefix();
        if ($raw === null) {
            return $defaultPrefix;
        }
        $cleaned = preg_replace('/\W/', '', $raw) ?? $defaultPrefix;

        return $cleaned !== '' ? $cleaned : $defaultPrefix;
    }
}
