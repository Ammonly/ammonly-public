<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Wishlist\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Cms\Ecommerce\Catalog\Infrastructure\Hydrator\CmsCatalogHydrator;
use App\Modules\Cms\Ecommerce\Wishlist\Domain\Model\CmsWishlistItem;
use App\Modules\Cms\Ecommerce\Wishlist\Domain\Repository\CmsWishlistRepositoryInterface;
use PDO;

/**
 * MariaDB / PDO repository for Tier 4 storefront wishlists (`s_mod_shop_wishlist_records`).
 *
 * Enforces strict BOLA isolation (`customer_id = :cid`), `special_access = 1`,
 * explicit column projections (zero `SELECT *`), and O(1) batch product hydration.
 *
 * @package App\Modules\Cms\Ecommerce\Wishlist\Infrastructure\Repository
 */
final readonly class SqlCmsWishlistRepository implements CmsWishlistRepositoryInterface
{
    private const string SQL_SELECT_ID_FROM = 'SELECT `id` FROM `';
    private const string ACTIVE_WHERE_CLAUSE =
        'WHERE w.`customer_id` = :cid AND w.`special_access` = 1 '
        . 'AND p.`is_for_sale` = 1 AND p.`special_access` = 1 '
        . 'AND (p.`sale_start_date` IS NULL OR p.`sale_start_date` <= :p_today_end) '
        . 'AND (p.`sale_end_date` IS NULL OR p.`sale_end_date` >= :p_today_start) ';

    private const string PRODUCT_COLS =
        'p.`id`, p.`supplier_id`, p.`product_name`, p.`slug`, p.`category_id`, '
        . 'p.`sales_price_gross`, p.`sales_price_net`, p.`tax_rate`, p.`currency`, p.`unit`, '
        . 'p.`is_for_sale`, p.`sale_start_date`, p.`sale_end_date`, p.`sku`, p.`barcode`, '
        . 'p.`thumbnail_url`, p.`images`, p.`short_description`, p.`full_description`, '
        . 'p.`has_variants`, p.`stock_quantity`, p.`is_featured`, p.`special_access`, '
        . 'sup.`name` AS `supplier_name`, sup.`logo_url` AS `supplier_logo_url`, '
        . 'sup.`slug` AS `supplier_slug`';

    private CmsCatalogHydrator $hydrator;
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?CmsCatalogHydrator $hydrator = null,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? CmsTierContext::prefix();
        $this->hydrator = $hydrator ?? new CmsCatalogHydrator($this->tablePrefix);
    }

    /** {@inheritdoc} */
    public function findActiveItemsForCustomer(int $customerId, int $limit = 100, int $offset = 0): array
    {
        if ($customerId <= 0) {
            return [];
        }
        $safeLimit = min(100, max(1, $limit));
        $safeOffset = max(0, $offset);

        $sql = 'SELECT w.`id` AS `wishlist_id`, w.`customer_id`, w.`product_id`, w.`variant_id`, '
            . 'w.`created_at` AS `wishlist_created_at`, ' . self::PRODUCT_COLS . ' '
            . $this->activeFromJoinSql()
            . "LEFT JOIN `{$this->tablePrefix}mod_suppliers_records` sup ON sup.`id` = p.`supplier_id` "
            . self::ACTIVE_WHERE_CLAUSE
            . 'ORDER BY w.`created_at` DESC, w.`id` DESC '
            . 'LIMIT ' . $safeLimit . ' OFFSET ' . $safeOffset;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':cid' => $customerId] + $this->saleWindowBounds());
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }

        $products = $this->hydrator->hydrateProductsBatch($rows, $this->pdo);
        $productMap = [];
        foreach ($products as $prod) {
            $productMap[$prod->id] = $prod;
        }

        $items = [];
        foreach ($rows as $row) {
            $prodId = (int) $row['product_id'];
            $items[] = new CmsWishlistItem(
                id: (int) $row['wishlist_id'],
                customerId: (int) $row['customer_id'],
                productId: $prodId,
                variantId: (int) $row['variant_id'],
                createdAt: (string) $row['wishlist_created_at'],
                product: $productMap[$prodId] ?? null,
            );
        }

        return $items;
    }

    /** {@inheritdoc} */
    public function findActiveProductIdsForCustomer(int $customerId): array
    {
        if ($customerId <= 0) {
            return [];
        }

        $sql = 'SELECT DISTINCT w.`product_id` '
            . $this->activeFromJoinSql()
            . self::ACTIVE_WHERE_CLAUSE
            . 'ORDER BY w.`created_at` DESC, w.`id` DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':cid' => $customerId] + $this->saleWindowBounds());

        $ids = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $rawId) {
            $pid = (int) $rawId;
            if ($pid > 0 && !in_array($pid, $ids, true)) {
                $ids[] = $pid;
            }
        }

        return $ids;
    }

    /** {@inheritdoc} */
    public function countActiveForCustomer(int $customerId): int
    {
        if ($customerId <= 0) {
            return 0;
        }

        $sql = 'SELECT COUNT(DISTINCT w.`id`) ' . $this->activeFromJoinSql() . self::ACTIVE_WHERE_CLAUSE;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':cid' => $customerId] + $this->saleWindowBounds());

        return (int) $stmt->fetchColumn();
    }

    /** {@inheritdoc} */
    public function hasActiveItem(int $customerId, int $productId, int $variantId = 0): bool
    {
        if ($customerId <= 0 || $productId <= 0 || $variantId < 0) {
            return false;
        }

        $sql = self::SQL_SELECT_ID_FROM . $this->wishlistTable() . '` '
            . 'WHERE `customer_id` = :cid AND `product_id` = :pid '
            . 'AND `variant_id` = :vid AND `special_access` = 1 LIMIT 1';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':cid' => $customerId,
            ':pid' => $productId,
            ':vid' => $variantId,
        ]);

        return $stmt->fetchColumn() !== false;
    }

    /** {@inheritdoc} */
    public function upsertActiveItem(int $customerId, int $productId, int $variantId = 0): bool
    {
        if ($customerId <= 0 || $productId <= 0 || $variantId < 0) {
            return false;
        }

        $wishlistTable = $this->wishlistTable();
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $sql = "INSERT INTO `{$wishlistTable}` "
                . '(`customer_id`, `product_id`, `variant_id`, `special_access`) '
                . 'VALUES (:cid, :pid, :vid, 1) '
                . 'ON CONFLICT(`customer_id`, `product_id`, `variant_id`) '
                . 'DO UPDATE SET `special_access` = 1, `created_at` = CURRENT_TIMESTAMP';
        } else {
            $sql = "INSERT INTO `{$wishlistTable}` "
                . '(`customer_id`, `product_id`, `variant_id`, `special_access`) '
                . 'VALUES (:cid, :pid, :vid, 1) '
                . 'ON DUPLICATE KEY UPDATE `special_access` = 1, `created_at` = CURRENT_TIMESTAMP(6)';
        }

        $stmt = $this->pdo->prepare($sql);

        return $stmt->execute([
            ':cid' => $customerId,
            ':pid' => $productId,
            ':vid' => $variantId,
        ]);
    }

    /** {@inheritdoc} */
    public function softRemoveItem(int $customerId, int $productId, ?int $variantId = null): int
    {
        if ($customerId <= 0 || $productId <= 0) {
            return 0;
        }

        $wishlistTable = $this->wishlistTable();
        if ($variantId !== null && $variantId >= 0) {
            $sql = "UPDATE `{$wishlistTable}` SET `special_access` = 3 "
                . 'WHERE `customer_id` = :cid AND `product_id` = :pid '
                . 'AND `variant_id` = :vid AND `special_access` = 1';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':cid' => $customerId,
                ':pid' => $productId,
                ':vid' => $variantId,
            ]);

            return $stmt->rowCount();
        }

        $sql = "UPDATE `{$wishlistTable}` SET `special_access` = 3 "
            . 'WHERE `customer_id` = :cid AND `product_id` = :pid AND `special_access` = 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':cid' => $customerId,
            ':pid' => $productId,
        ]);

        return $stmt->rowCount();
    }

    /** {@inheritdoc} */
    public function isProductEligibleForWishlist(int $productId, int $variantId = 0): bool
    {
        if ($productId <= 0 || $variantId < 0) {
            return false;
        }

        $sql = self::SQL_SELECT_ID_FROM . $this->productsTable() . '` '
            . 'WHERE `id` = :pid AND `is_for_sale` = 1 AND `special_access` = 1 '
            . 'AND (`sale_start_date` IS NULL OR `sale_start_date` <= :p_today_end) '
            . 'AND (`sale_end_date` IS NULL OR `sale_end_date` >= :p_today_start) LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':pid' => $productId] + $this->saleWindowBounds());
        $eligible = $stmt->fetchColumn() !== false;

        if ($eligible && $variantId > 0) {
            $vSql = "SELECT `id` FROM `{$this->tablePrefix}mod_product_variants_records` "
                . 'WHERE `id` = :vid AND `product_id` = :pid AND `special_access` = 1 LIMIT 1';
            $vStmt = $this->pdo->prepare($vSql);
            $vStmt->execute([':vid' => $variantId, ':pid' => $productId]);
            $eligible = $vStmt->fetchColumn() !== false;
        }

        return $eligible;
    }

    /** {@inheritdoc} */
    public function filterEligibleProductIds(array $productIds): array
    {
        $cleanIds = [];
        foreach ($productIds as $id) {
            if ($id > 0 && !in_array($id, $cleanIds, true)) {
                $cleanIds[] = $id;
            }
        }
        if ($cleanIds === []) {
            return [];
        }

        $placeholders = [];
        $params = [];
        foreach ($cleanIds as $idx => $pid) {
            $key = ':pid_' . $idx;
            $placeholders[] = $key;
            $params[$key] = $pid;
        }

        $sql = self::SQL_SELECT_ID_FROM . $this->productsTable() . '` '
            . 'WHERE `id` IN (' . implode(', ', $placeholders) . ') '
            . 'AND `is_for_sale` = 1 AND `special_access` = 1 '
            . 'AND (`sale_start_date` IS NULL OR `sale_start_date` <= :p_today_end) '
            . 'AND (`sale_end_date` IS NULL OR `sale_end_date` >= :p_today_start)';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params + $this->saleWindowBounds());

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    private function activeFromJoinSql(): string
    {
        return 'FROM `' . $this->wishlistTable() . '` w '
            . 'INNER JOIN `' . $this->productsTable() . '` p ON p.`id` = w.`product_id` ';
    }

    private function wishlistTable(): string
    {
        return $this->tablePrefix . 'mod_shop_wishlist_records';
    }

    private function productsTable(): string
    {
        return $this->tablePrefix . 'mod_products_records';
    }

    /** @return array{':p_today_start': string, ':p_today_end': string} */
    private function saleWindowBounds(): array
    {
        $today = gmdate('Y-m-d');
        return [':p_today_start' => $today . ' 00:00:00', ':p_today_end' => $today . ' 23:59:59'];
    }
}
