<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Ecommerce\Checkout\Domain\Repository\CmsGraceAccessoryCatalogRepositoryInterface;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use PDO;

/**
 * PDO repository for Grace Window accessory catalog product queries, category visibility maps, and parcel weights.
 */
final readonly class SqlCmsGraceAccessoryCatalogRepository implements CmsGraceAccessoryCatalogRepositoryInterface
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? CmsTierContext::prefix();
    }

    /** @return ?array<string, mixed> */
    public function findAvailableAccessoryProduct(int $productId): ?array
    {
        if ($productId <= 0) {
            return null;
        }
        $productsTable = $this->tablePrefix . 'mod_products_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $productsTable);
        if ($cols === []) {
            return null;
        }
        $opt = '';
        $optCols = [
            'category_id', 'stock_quantity', 'view_access', 'parcel_size',
            'weight_kg', 'sale_start_date', 'sale_end_date', 'is_digital_or_custom',
        ];
        foreach ($optCols as $c) {
            if (isset($cols[$c])) {
                $opt .= ', `' . $c . '`';
            }
        }
        $quotedProducts = SqlIdentifierValidator::quote($productsTable);
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `product_name`, `sku`, `sales_price_net`, `sales_price_gross`, `tax_rate`' . $opt . ' '
            . "FROM {$quotedProducts} "
            . 'WHERE `id` = :pid AND `is_for_sale` = 1 AND `special_access` = 1 LIMIT 1'
        );
        $stmt->execute([':pid' => $productId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return ?array<int, array<string, mixed>> */
    public function fetchCategoryAccessHierarchyMap(): ?array
    {
        $catTable = CmsTierContext::tier($this->tablePrefix)->moduleTable('categories');
        $catCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $catTable);
        if ($catCols === []) {
            return null;
        }

        $quotedCat = SqlIdentifierValidator::quote($catTable);
        $coSelect = (new CoOwnerSnapshotColumn())->selectOrNull($this->pdo, $catTable, $quotedCat);
        $present = array_intersect(['parent_id', 'special_access', 'view_access', 'owner'], array_keys($catCols));
        $optSql = $present !== [] ? ', `' . implode('`, `', $present) . '`' : '';
        $stmt = $this->pdo->query("SELECT `id`{$optSql}, {$coSelect} FROM {$quotedCat}");
        if ($stmt === false) {
            return null;
        }

        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['id']] = $row;
        }

        return $map;
    }

    public function sumOrderItemsWeightKg(int $orderId): float
    {
        $productsTable = $this->tablePrefix . 'mod_products_records';
        $itemsTable = $this->tablePrefix . 'mod_order_items_records';
        $pCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $productsTable);
        $iCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $itemsTable);
        if ($orderId <= 0 || !isset($pCols['weight_kg'], $iCols['product_id'])) {
            return 0.0;
        }

        $quotedItems = SqlIdentifierValidator::quote($itemsTable);
        $quotedProducts = SqlIdentifierValidator::quote($productsTable);
        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(COALESCE(p.`weight_kg`, 0) * i.`quantity`), 0) '
            . "FROM {$quotedItems} i "
            . "LEFT JOIN {$quotedProducts} p ON p.`id` = i.`product_id` "
            . 'WHERE i.`order_id` = :oid'
        );
        $stmt->execute([':oid' => $orderId]);

        return round((float) $stmt->fetchColumn(), 3);
    }
}
