<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Catalog\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Commerce\Catalog\Infrastructure\Repository\SqlSmartSearchFinderRepository;
use PDO;

/**
 * Unified CMS & Storefront Smart Search Service.
 *
 * Searches across CMS Articles, Categories, Storefront Products, and Services
 * while enforcing language filtering and 3-tier view_access ('guest', 'public', 'private').
 *
 * @package App\Core\Commerce\Catalog\Application\Service
 */
final readonly class SmartSearchFinderService
{
    private SqlSmartSearchFinderRepository $repository;
    private TierVisibilityAccessPolicy $accessPolicy;

    public function __construct(
        PDO|SqlSmartSearchFinderRepository $pdoOrRepository,
        ?TierVisibilityAccessPolicy $accessPolicy = null,
        ?string $tablePrefix = null
    ) {
        $this->repository = $pdoOrRepository instanceof SqlSmartSearchFinderRepository
            ? $pdoOrRepository
            : new SqlSmartSearchFinderRepository($pdoOrRepository, $tablePrefix);
        $this->accessPolicy = $accessPolicy ?? new TierVisibilityAccessPolicy();
    }

    /**
     * Executes a unified search across CMS articles, categories, products, and services.
     *
     * @param array<string, mixed> $contextOverrides
     * @return array{
     *     query: string,
     *     total_count: int,
     *     articles: list<array<string, mixed>>,
     *     categories: list<array<string, mixed>>,
     *     products: list<array<string, mixed>>,
     *     services: list<array<string, mixed>>,
     *     items: list<array<string, mixed>>
     * }
     */
    public function search(
        string $query,
        string $languageCode = '*',
        bool $isAuthenticated = false,
        ?int $userId = null,
        int $limitPerGroup = 10,
        bool $recordTelemetry = true,
        array $contextOverrides = [],
    ): array {
        $cleanQuery = trim($query);
        if ($cleanQuery === '') {
            return [
                'query'       => '',
                'total_count' => 0,
                'articles'    => [],
                'categories'  => [],
                'products'    => [],
                'services'    => [],
                'items'       => [],
            ];
        }

        $safeLimit = max(1, min(50, $limitPerGroup));
        $visitorContext = array_merge([
            'is_authenticated' => $isAuthenticated,
            'user_id'          => $userId,
            'client_id'        => $userId,
            'identity_space'   => 'customer',
        ], $contextOverrides);
        $categoryMap = $this->indexCategoryAccessRows($this->repository->findAllCategoryAccessRows());

        $articles = $this->searchArticles($cleanQuery, $languageCode, $visitorContext, $categoryMap, $safeLimit);
        $categories = $this->searchCategories($cleanQuery, $languageCode, $visitorContext, $categoryMap, $safeLimit);
        $products = $this->searchProducts($cleanQuery, $safeLimit, $visitorContext, $categoryMap, $languageCode);
        $services = $this->searchServices($cleanQuery, $safeLimit, $visitorContext, $categoryMap);
        $allItems = array_merge($articles, $categories, $products, $services);
        if ($allItems === [] && $recordTelemetry) {
            $this->repository->recordZeroResultQuery($cleanQuery, $languageCode !== '*' ? $languageCode : 'en');
        }

        return [
            'query'       => $cleanQuery,
            'total_count' => count($allItems),
            'articles'    => $articles,
            'categories'  => $categories,
            'products'    => $products,
            'services'    => $services,
            'items'       => $allItems,
        ];
    }

    /**
     * @param array<string, mixed>               $visitorContext
     * @param array<int, array<string, mixed>>   $categoryMap
     * @return list<array<string, mixed>>
     */
    private function searchArticles(
        string $query,
        string $languageCode,
        array $visitorContext,
        array $categoryMap,
        int $limit
    ): array {
        $rows = $this->repository->findMatchingArticles($query, $languageCode, $limit);
        $filtered = $this->accessPolicy->filterAccessibleEntities($rows, $visitorContext);

        $results = [];
        foreach ($filtered as $row) {
            $categoryId = isset($row['category_id']) ? (int) $row['category_id'] : null;
            if (!$this->isCategoryAccessible($categoryId, $categoryMap, $visitorContext)) {
                continue;
            }
            $results[] = [
                'type'    => 'article',
                'id'      => (int) $row['id'],
                'title'   => (string) $row['title'],
                'url'     => '/cms/' . ltrim((string) $row['slug'], '/'),
                'summary' => (string) ($row['excerpt'] ?? ''),
                'price'   => null,
            ];
        }

        return $results;
    }

    /**
     * @param array<string, mixed>               $visitorContext
     * @param array<int, array<string, mixed>>   $categoryMap
     * @return list<array<string, mixed>>
     */
    private function searchCategories(
        string $query,
        string $languageCode,
        array $visitorContext,
        array $categoryMap,
        int $limit
    ): array {
        $rows = $this->repository->findMatchingCategories($query, $languageCode, $limit);
        $filtered = $this->accessPolicy->filterAccessibleEntities($rows, $visitorContext);

        $results = [];
        foreach ($filtered as $row) {
            $catId = (int) $row['id'];
            if (!$this->isCategoryAccessible($catId, $categoryMap, $visitorContext)) {
                continue;
            }
            $results[] = [
                'type'    => 'category',
                'id'      => $catId,
                'title'   => (string) $row['category_name'],
                'url'     => '/cms/category/' . ltrim((string) $row['slug'], '/'),
                'summary' => (string) ($row['description'] ?? ''),
                'price'   => null,
            ];
        }

        return $results;
    }

    /**
     * @param array<string, mixed>               $visitorContext
     * @param array<int, array<string, mixed>>   $categoryMap
     * @return list<array<string, mixed>>
     */
    private function searchProducts(
        string $query,
        int $limit,
        array $visitorContext = [],
        array $categoryMap = [],
        string $languageCode = '*'
    ): array {
        $rows = $this->repository->findMatchingProducts($query, $limit, $languageCode);

        $results = [];
        foreach ($rows as $row) {
            $categoryId = isset($row['category_id']) ? (int) $row['category_id'] : null;
            if (!$this->isCategoryAccessible($categoryId, $categoryMap, $visitorContext)) {
                continue;
            }
            $results[] = [
                'type'          => 'product',
                'id'            => (int) $row['id'],
                'title'         => (string) $row['product_name'],
                'url'           => '/cms/p/' . ltrim((string) $row['slug'], '/'),
                'summary'       => (string) ($row['short_description'] ?? ''),
                'sku'           => isset($row['sku']) ? (string) $row['sku'] : null,
                'barcode'       => isset($row['barcode']) ? (string) $row['barcode'] : null,
                'thumbnail_url' => isset($row['thumbnail_url']) ? (string) $row['thumbnail_url'] : null,
                'is_available'  => !isset($row['is_for_sale']) || (bool) $row['is_for_sale'],
                'has_variants'  => !empty($row['has_variants']),
                'price'         => (float) ($row['sales_price_gross'] ?? 0),
                'currency'      => trim((string) ($row['currency'] ?? '')) !== ''
                    ? trim((string) $row['currency'])
                    : $this->repository->resolveDefaultCurrency(),
            ];
        }

        return $results;
    }

    /**
     * @param array<string, mixed>               $visitorContext
     * @param array<int, array<string, mixed>>   $categoryMap
     * @return list<array<string, mixed>>
     */
    private function searchServices(
        string $query,
        int $limit,
        array $visitorContext = [],
        array $categoryMap = []
    ): array {
        $rows = $this->repository->findMatchingServices($query, $limit);

        $results = [];
        foreach ($rows as $row) {
            $categoryId = isset($row['category_id']) ? (int) $row['category_id'] : null;
            if (!$this->isCategoryAccessible($categoryId, $categoryMap, $visitorContext)) {
                continue;
            }
            $slug = ltrim((string) ($row['slug'] ?? ''), '/');
            $serviceUrl = $slug !== ''
                ? '/cms/service/' . $slug
                : '/cms/services#service-' . (int) $row['id'];
            $results[] = [
                'type'          => 'service',
                'id'            => (int) $row['id'],
                'title'         => (string) $row['service_name'],
                'url'           => $serviceUrl,
                'summary'       => (string) ($row['short_description'] ?? ''),
                'sku'           => isset($row['sku']) ? (string) $row['sku'] : null,
                'thumbnail_url' => isset($row['thumbnail_url']) ? (string) $row['thumbnail_url'] : null,
                'price'         => (float) ($row['sales_price_gross'] ?? 0),
                'currency'      => trim((string) ($row['currency'] ?? '')) !== ''
                    ? trim((string) $row['currency'])
                    : $this->repository->resolveDefaultCurrency(),
            ];
        }

        return $results;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function indexCategoryAccessRows(array $rows): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            if (isset($row['id'])) {
                $indexed[(int) $row['id']] = $row;
            }
        }

        return $indexed;
    }

    /**
     * @param array<int, array<string, mixed>> $categoryMap
     * @param array<string, mixed>             $visitorContext
     */
    private function isCategoryAccessible(?int $categoryId, array $categoryMap, array $visitorContext): bool
    {
        if ($categoryId === null || $categoryId <= 0) {
            return true;
        }

        $currentId = $categoryId;
        $visited = [];
        while ($currentId !== null) {
            if (
                isset($visited[$currentId])
                || !isset($categoryMap[$currentId])
                || !$this->isSingleCategoryRowAccessible($categoryMap[$currentId], $visitorContext)
            ) {
                return false;
            }
            $visited[$currentId] = true;
            $parentId = (int) ($categoryMap[$currentId]['parent_id'] ?? 0);
            $currentId = $parentId > 0 ? $parentId : null;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $cat
     * @param array<string, mixed> $visitorContext
     */
    private function isSingleCategoryRowAccessible(array $cat, array $visitorContext): bool
    {
        $isActive = (int) ($cat['is_active'] ?? 1) === 1 && (int) ($cat['special_access'] ?? 1) === 1;
        $viewAccess = (string) ($cat['view_access'] ?? 'guest');

        return $isActive && $this->accessPolicy->canAccess($viewAccess, $visitorContext, $cat);
    }
}
