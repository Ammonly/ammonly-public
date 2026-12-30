<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Catalog\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;
use PDO;
use App\Core\Commerce\Catalog\Domain\Model\{Category, CmsService, CmsSupplier, Product};
use App\Core\Commerce\Catalog\Domain\Repository\CmsCatalogRepositoryInterface;
use App\Core\Commerce\Catalog\Infrastructure\Hydrator\CmsCatalogHydrator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Application\Service\ActiveTierContext;

/**
 * PDO-backed repository implementation for the Shop catalog with portable date-window filtering.
 *
 * @package App\Core\Commerce\Catalog\Infrastructure\Repository
 */
final class SqlTierCatalogRepository implements CmsCatalogRepositoryInterface, ResettableCacheInterface
{
    /** @var array<string, array{expires_at: int, items: list<Category>}> */
    private static array $categorySnapshotCache = [];
    private const string PROD_AVAILABILITY =
        'p.`is_for_sale` = 1 AND p.`special_access` = 1 '
        . 'AND (p.`sale_start_date` IS NULL OR p.`sale_start_date` <= :p_today_start) '
        . 'AND (p.`sale_end_date` IS NULL OR p.`sale_end_date` >= :p_today_end)';

    private const string SERV_AVAILABILITY =
        's.`is_for_sale` = 1 AND s.`special_access` = 1 '
        . 'AND (s.`sale_start_date` IS NULL OR s.`sale_start_date` <= :s_today_start) '
        . 'AND (s.`sale_end_date` IS NULL OR s.`sale_end_date` >= :s_today_end)';

    private const string PRODUCT_COLS =
        'p.`id`, p.`supplier_id`, p.`product_name`, p.`slug`, p.`category_id`, '
        . 'p.`sales_price_gross`, p.`sales_price_net`, p.`tax_rate`, p.`currency`, p.`unit`, '
        . 'p.`is_for_sale`, p.`sale_start_date`, p.`sale_end_date`, p.`sku`, p.`barcode`, '
        . 'p.`thumbnail_url`, p.`images`, p.`short_description`, p.`full_description`, '
        . 'p.`has_variants`, p.`stock_quantity`, p.`is_featured`, p.`special_access`';

    private const string SERVICE_COLS =
        's.`id`, s.`supplier_id`, s.`service_name`, s.`slug`, s.`category_id`, '
        . 's.`sales_price_gross`, s.`sales_price_net`, s.`tax_rate`, s.`currency`, s.`unit`, '
        . 's.`is_for_sale`, s.`sale_start_date`, s.`sale_end_date`, s.`sku`, s.`thumbnail_url`, '
        . 's.`short_description`, s.`full_description`, s.`special_access`';

    private const string CATEGORY_COLS =
        'c.`id`, c.`category_name`, c.`slug`, c.`parent_id`, c.`level`, c.`lft`, c.`rgt`, c.`path`, '
        . 'c.`category_scope`, c.`default_sort_mode`, c.`language_code`, c.`association_key`, '
        . 'c.`template_id`, c.`sidebar_position`, c.`view_access`, c.`heading_tag`, '
        . 'c.`item_heading_tag`, c.`description_position`, c.`lead_items_count`, c.`columns_count`, '
        . 'c.`show_subcategories`, c.`description`, c.`image_url`, c.`image_alt`, c.`meta_title`, '
        . 'c.`meta_description`, c.`meta_robots`, c.`canonical_url`, c.`sort_order`, '
        . 'c.`special_access`';

    private const string SUPPLIER_COLS =
        'sup.`id`, sup.`name`, sup.`slug`, sup.`logo_url`, sup.`website`, '
        . 'sup.`description`, sup.`is_public`, sup.`sort_order`';

    private const string SQL_SELECT = 'SELECT ';
    private const string SQL_LIMIT_ONE = ' LIMIT 1';
    private const string SQL_WHERE = 'WHERE ';
    private const string SQL_PRODUCTS_COUNT = ') AS `products_count`, ';
    private const string SQL_SERVICES_COUNT = ') AS `services_count` ';

    private readonly CmsCatalogHydrator $hydrator;
    private readonly string $tablePrefix;

    public function __construct(
        private readonly PDO $pdo,
        ?CmsCatalogHydrator $hydrator = null,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? ActiveTierContext::prefix();
        $this->hydrator = $hydrator ?? new CmsCatalogHydrator($this->tablePrefix);
    }

    public static function resetMemoryState(): void
    {
        self::$categorySnapshotCache = [];
    }

    public static function resetCategorySnapshotCache(): void
    {
        self::$categorySnapshotCache = [];
    }

    /** {@inheritdoc} */
    public function findProducts(
        array $filters = [], int $limit = 24, int $offset = 0, ?DateTimeImmutable $now = null
    ): array {
        [$sql, $params] = $this->buildProductsQuery($filters, false, $now);
        $sql .= ' LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $this->hydrator->hydrateProductsBatch($stmt->fetchAll(PDO::FETCH_ASSOC), $this->pdo);
    }

    /** {@inheritdoc} */
    public function countProducts(array $filters = [], ?DateTimeImmutable $now = null): int
    {
        [$sql, $params] = $this->buildProductsQuery($filters, true, $now);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /** {@inheritdoc} */
    public function findProductById(int $id, ?DateTimeImmutable $now = null): ?Product
    {
        return $this->findSingleProduct('p.`id` = :id', [':id' => $id], $now);
    }

    /** {@inheritdoc} */
    public function findProductBySlug(string $slug, ?DateTimeImmutable $now = null): ?Product
    {
        return $this->findSingleProduct('p.`slug` = :slug', [':slug' => $slug], $now);
    }

    /** {@inheritdoc} */
    public function findCategories(?DateTimeImmutable $now = null): array
    {
        $cacheKey = $now === null ? (spl_object_id($this->pdo) . '|' . $this->tablePrefix) : '';
        $ts = time();
        if ($cacheKey !== '' && isset(self::$categorySnapshotCache[$cacheKey])
            && self::$categorySnapshotCache[$cacheKey]['expires_at'] >= $ts
        ) {
            return self::$categorySnapshotCache[$cacheKey]['items'];
        }
        $sql = $this->buildCategorySelectSql('c.`special_access` = 1')
            . ' ORDER BY c.`sort_order` ASC, c.`category_name` ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($this->dualWindowParams($now));
        $items = array_map(
            fn(array $row): Category => $this->hydrator->hydrateCategory($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
        if ($cacheKey !== '') {
            self::$categorySnapshotCache[$cacheKey] = ['expires_at' => $ts + 60, 'items' => $items];
        }

        return $items;
    }

    /** {@inheritdoc} */
    public function findCategoryBySlug(string $slug, ?DateTimeImmutable $now = null): ?Category
    {
        $sql = $this->buildCategorySelectSql('c.`slug` = :slug AND c.`special_access` = 1')
            . self::SQL_LIMIT_ONE;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($this->dualWindowParams($now, [':slug' => $slug]));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrator->hydrateCategory($row) : null;
    }

    /** {@inheritdoc} */
    public function findFeaturedProducts(int $limit = 8, ?DateTimeImmutable $now = null): array
    {
        $today = ($now ?? new DateTimeImmutable())->format('Y-m-d');
        $sql = $this->selectProductsSql()
            . self::SQL_WHERE . self::PROD_AVAILABILITY . ' AND p.`is_featured` = 1 '
            . 'ORDER BY p.`id` DESC LIMIT ' . max(1, $limit);

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':p_today_start' => $today, ':p_today_end' => $today]);

        return $this->hydrator->hydrateProductsBatch($stmt->fetchAll(PDO::FETCH_ASSOC), $this->pdo);
    }

    /** {@inheritdoc} */
    public function findServices(
        array $filters = [], int $limit = 24, int $offset = 0, ?DateTimeImmutable $now = null
    ): array {
        $today = ($now ?? new DateTimeImmutable())->format('Y-m-d');
        $sql = $this->selectServicesSql() . self::SQL_WHERE . self::SERV_AVAILABILITY . ' ';
        $params = [':s_today_start' => $today, ':s_today_end' => $today];

        if (!empty($filters['category_id'])) {
            $sql .= 'AND s.`category_id` = :cid ';
            $params[':cid'] = (int) $filters['category_id'];
        }
        if (!empty($filters['query'])) {
            $term = SqlParameterSanitizer::likeContains(trim((string) $filters['query']));
            $sql .= 'AND (s.`service_name` LIKE :q_name OR s.`short_description` LIKE :q_desc) ';
            $params[':q_name'] = $term;
            $params[':q_desc'] = $term;
        }

        $sql .= 'ORDER BY s.`id` DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return array_map(
            fn(array $row): CmsService => $this->hydrator->hydrateService($row, $this->pdo),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /** {@inheritdoc} */
    public function findServicesByCategoryId(
        int $categoryId, int $limit = 24, int $offset = 0, ?DateTimeImmutable $now = null
    ): array {
        return $this->findServices(['category_id' => $categoryId], $limit, $offset, $now);
    }

    /** {@inheritdoc} */
    public function findServiceById(int $id, ?DateTimeImmutable $now = null): ?CmsService
    {
        return $this->findSingleService('s.`id` = :id', [':id' => $id], $now);
    }

    /** {@inheritdoc} */
    public function findServiceBySlug(string $slug, ?DateTimeImmutable $now = null): ?CmsService
    {
        return $this->findSingleService('s.`slug` = :slug', [':slug' => $slug], $now);
    }

    /** {@inheritdoc} */
    public function findSuppliers(?DateTimeImmutable $now = null): array
    {
        $sql = $this->buildSupplierSelectSql('sup.`is_public` = 1') . ' ORDER BY sup.`sort_order` ASC, sup.`name` ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($this->dualWindowParams($now));

        return array_map(
            fn(array $row): CmsSupplier => $this->hydrator->hydrateSupplier($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /** {@inheritdoc} */
    public function findSupplierBySlug(string $slug, ?DateTimeImmutable $now = null): ?CmsSupplier
    {
        $sql = $this->buildSupplierSelectSql('sup.`slug` = :slug AND sup.`is_public` = 1') . self::SQL_LIMIT_ONE;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($this->dualWindowParams($now, [':slug' => $slug]));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrator->hydrateSupplier($row) : null;
    }

    /** @param array<string, mixed> $params */
    private function findSingleProduct(string $predicate, array $params, ?DateTimeImmutable $now): ?Product
    {
        $today = ($now ?? new DateTimeImmutable())->format('Y-m-d');
        $sql = $this->selectProductsSql() . "WHERE {$predicate} AND " . self::PROD_AVAILABILITY . self::SQL_LIMIT_ONE;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params + [':p_today_start' => $today, ':p_today_end' => $today]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrator->hydrateProduct($row, true, $this->pdo) : null;
    }

    /** @param array<string, mixed> $params */
    private function findSingleService(string $predicate, array $params, ?DateTimeImmutable $now): ?CmsService
    {
        $today = ($now ?? new DateTimeImmutable())->format('Y-m-d');
        $sql = $this->selectServicesSql() . "WHERE {$predicate} AND " . self::SERV_AVAILABILITY . self::SQL_LIMIT_ONE;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params + [':s_today_start' => $today, ':s_today_end' => $today]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrator->hydrateService($row, $this->pdo) : null;
    }

    private function selectServicesSql(): string
    {
        $servCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->tablePrefix . 'mod_services_records');
        $extra = isset($servCols['tax_class']) ? ', s.`tax_class`' : '';

        return self::SQL_SELECT . self::SERVICE_COLS . $extra . ', sup.`name` AS `supplier_name`, '
            . 'sup.`logo_url` AS `supplier_logo_url`, sup.`slug` AS `supplier_slug` '
            . "FROM `{$this->tablePrefix}mod_services_records` s "
            . "LEFT JOIN `{$this->tablePrefix}mod_suppliers_records` sup ON s.`supplier_id` = sup.`id` ";
    }

    private function selectProductsSql(): string
    {
        $prodCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->tablePrefix . 'mod_products_records');
        $catCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->tablePrefix . 'mod_categories_records');
        $extra = isset($prodCols['google_product_category']) ? ', p.`google_product_category`' : '';
        if (isset($prodCols['tax_class'])) {
            $extra .= ', p.`tax_class`';
        }
        $catJoin = '';
        if (isset($catCols['google_product_category'])) {
            $extra .= ', cat.`google_product_category` AS `category_google_product_category`';
            $catJoin = "LEFT JOIN `{$this->tablePrefix}mod_categories_records` cat ON p.`category_id` = cat.`id` ";
        }

        return self::SQL_SELECT . self::PRODUCT_COLS . $extra . ', sup.`name` AS `supplier_name`, '
            . 'sup.`logo_url` AS `supplier_logo_url`, sup.`slug` AS `supplier_slug` '
            . "FROM `{$this->tablePrefix}mod_products_records` p "
            . "LEFT JOIN `{$this->tablePrefix}mod_suppliers_records` sup ON p.`supplier_id` = sup.`id` " . $catJoin;
    }

    private function buildCategorySelectSql(string $whereClause): string
    {
        $catCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->tablePrefix . 'mod_categories_records');
        $pageCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->tablePrefix . 'mod_pages_records');
        $extra = isset($catCols['google_product_category']) ? ', c.`google_product_category`' : '';
        if (isset($catCols['updated_at'])) {
            $extra .= ', c.`updated_at`';
        }
        if (isset($catCols['icon_class'])) {
            $extra .= ', c.`icon_class`';
        }
        if (isset($catCols['intro'])) {
            $extra .= ', c.`intro`';
        }
        if (isset($catCols['display_options_json'])) {
            $extra .= ', c.`display_options_json`';
        }
        if (isset($catCols['owner'])) {
            $extra .= ', c.`owner`';
        }
        if (isset($catCols['shared_with'])) {
            $extra .= ', c.`shared_with`';
        }
        $artSelect = $pageCols !== [] ? ', COALESCE(pgc.`cnt`, 0) AS `articles_count` ' : ', 0 AS `articles_count` ';
        $artJoin = $pageCols !== []
            ? "LEFT JOIN (SELECT pg.`category_id`, COUNT(*) AS `cnt` FROM `{$this->tablePrefix}mod_pages_records` pg "
                . "WHERE pg.`is_active` = 1 AND pg.`special_access` = 1 AND pg.`status` = 'active' "
                . 'GROUP BY pg.`category_id`) pgc ON pgc.`category_id` = c.`id` '
            : '';

        return self::SQL_SELECT . self::CATEGORY_COLS . $extra . ', '
            . 'COALESCE(pc.`cnt`, 0' . self::SQL_PRODUCTS_COUNT
            . 'COALESCE(sc.`cnt`, 0)' . ' AS `services_count`' . $artSelect
            . "FROM `{$this->tablePrefix}mod_categories_records` c "
            . 'LEFT JOIN (SELECT p.`category_id`, COUNT(*) AS `cnt` '
            . "FROM `{$this->tablePrefix}mod_products_records` p "
            . self::SQL_WHERE . self::PROD_AVAILABILITY . ' GROUP BY p.`category_id`) pc ON pc.`category_id` = c.`id` '
            . 'LEFT JOIN (SELECT s.`category_id`, COUNT(*) AS `cnt` '
            . "FROM `{$this->tablePrefix}mod_services_records` s "
            . self::SQL_WHERE . self::SERV_AVAILABILITY . ' GROUP BY s.`category_id`) sc ON sc.`category_id` = c.`id` '
            . $artJoin . self::SQL_WHERE . $whereClause;
    }

    private function buildSupplierSelectSql(string $whereClause): string
    {
        return self::SQL_SELECT . self::SUPPLIER_COLS . ', '
            . 'COALESCE(pc.`cnt`, 0' . self::SQL_PRODUCTS_COUNT
            . 'COALESCE(sc.`cnt`, 0' . self::SQL_SERVICES_COUNT
            . "FROM `{$this->tablePrefix}mod_suppliers_records` sup "
            . 'LEFT JOIN (SELECT p.`supplier_id`, COUNT(*) AS `cnt` '
            . "FROM `{$this->tablePrefix}mod_products_records` p "
            . self::SQL_WHERE . self::PROD_AVAILABILITY
            . ' GROUP BY p.`supplier_id`) pc ON pc.`supplier_id` = sup.`id` '
            . 'LEFT JOIN (SELECT s.`supplier_id`, COUNT(*) AS `cnt` '
            . "FROM `{$this->tablePrefix}mod_services_records` s "
            . self::SQL_WHERE . self::SERV_AVAILABILITY
            . ' GROUP BY s.`supplier_id`) sc ON sc.`supplier_id` = sup.`id` '
            . self::SQL_WHERE . $whereClause;
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function dualWindowParams(?DateTimeImmutable $now, array $extra = []): array
    {
        $today = ($now ?? new DateTimeImmutable())->format('Y-m-d');

        return $extra + [
            ':p_today_start' => $today,
            ':p_today_end'   => $today,
            ':s_today_start' => $today,
            ':s_today_end'   => $today,
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildProductsQuery(array $filters, bool $isCount, ?DateTimeImmutable $now = null): array
    {
        if (!array_key_exists('has_product_translations', $filters)) {
            $filters['has_product_translations'] = SqlTableSchemaHelper::getTableColumns(
                $this->pdo,
                $this->tablePrefix . 'mod_product_translations_records'
            ) !== [];
        }
        return CmsCatalogSqlQueryBuilder::buildProductsQuery($this->selectProductsSql(), $filters, $isCount, $now);
    }
}
