<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Persistence adapter reading and writing Shop carts/items and CRM Carts + inventory rows.
 *
 * Security invariant: Never selects or copies `session_token` or `recovery_token` into CRM tables.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlShopCartSyncRepository
{
    private const string SELECT_ID_PREFIX = 'SELECT `id` FROM `';

    public function __construct(
        PDO $pdo,
        private SqlShopSalesSyncSchemaInspector $schema,
    ) {
        unset($pdo);
    }

    private static function shopCartsTable(): string
    {
        return AppTier::shop()->moduleTable('cart');
    }

    private static function shopItemsTable(): string
    {
        return AppTier::shop()->moduleTable('cart_items');
    }

    private static function crmCartsTable(): string
    {
        return AppTier::crm()->moduleTable('carts');
    }

    private static function crmItemsTable(): string
    {
        return AppTier::crm()->moduleSubTable('carts_inventory');
    }

    public function canAccessShop(): bool
    {
        return $this->schema->tableExists(self::shopCartsTable());
    }

    public function canAccessCrm(): bool
    {
        return $this->schema->tableExists(self::crmCartsTable());
    }

    /** @return array<string, mixed>|null */
    public function findShopCartById(int $shopCartId): ?array
    {
        if ($shopCartId <= 0 || !$this->canAccessShop()) {
            return null;
        }
        $wanted = [
            'id', 'user_id', 'contact_id', 'company_id', 'customer_email',
            'customer_first_name', 'customer_last_name', 'coupon_code', 'cart_status',
            'crm_cart_id', 'currency', 'items_count', 'total_net', 'total_gross',
            'last_activity_at', 'expires_at', 'special_access', 'created_at', 'updated_at',
        ];
        $cols = $this->intersectColumnSql(self::shopCartsTable(), $wanted);
        if ($cols === '') {
            return null;
        }
        $stmt = $this->schema->pdoForTable(self::shopCartsTable())->prepare(
            "SELECT {$cols} FROM `" . self::shopCartsTable() . '` WHERE `id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $shopCartId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return list<array<string, mixed>> */
    public function fetchShopCartItems(int $shopCartId): array
    {
        if ($shopCartId <= 0 || !$this->schema->tableExists(self::shopItemsTable())) {
            return [];
        }
        $wanted = [
            'id', 'cart_id', 'item_type', 'product_id', 'variant_id', 'service_id',
            'item_name', 'sku', 'unit_price_net', 'unit_price_gross', 'tax_rate',
            'quantity', 'total_gross', 'attributes_snapshot', 'created_at', 'updated_at',
        ];
        $cols = $this->intersectColumnSql(self::shopItemsTable(), $wanted);
        $stmt = $this->schema->pdoForTable(self::shopItemsTable())->prepare(
            "SELECT {$cols} FROM `" . self::shopItemsTable() . '` WHERE `cart_id` = :cid ORDER BY `id` ASC'
        );
        $stmt->execute([':cid' => $shopCartId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    public function findCrmCartById(int $crmCartId): ?array
    {
        if ($crmCartId <= 0 || !$this->canAccessCrm()) {
            return null;
        }
        $wanted = [
            'id', 'cart_number', 'subject', 'cart_status', 'identification_type',
            'contact_id', 'company_id', 'opportunity_id', 'quote_id', 'order_id',
            'shop_cart_id', 'customer_email', 'customer_first_name', 'customer_last_name',
            'currency', 'items_count', 'subtotal', 'tax_total', 'grand_total',
            'special_access', 'owner', 'created_by', 'created_at', 'updated_at',
        ];
        $cols = $this->intersectColumnSql(self::crmCartsTable(), $wanted);
        $stmt = $this->schema->pdoForTable(self::crmCartsTable())->prepare(
            "SELECT {$cols} FROM `" . self::crmCartsTable() . '` WHERE `id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $crmCartId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findCrmCartIdByShopId(int $shopCartId): ?int
    {
        if (
            $shopCartId <= 0
            || !$this->canAccessCrm()
            || !$this->schema->hasColumn(self::crmCartsTable(), 'shop_cart_id')
        ) {
            return null;
        }
        $stmt = $this->schema->pdoForTable(self::crmCartsTable())->prepare(
            self::SELECT_ID_PREFIX . self::crmCartsTable() . '` WHERE `shop_cart_id` = :sid LIMIT 1'
        );
        $stmt->execute([':sid' => $shopCartId]);
        $val = $stmt->fetchColumn();

        return ($val !== false && (int) $val > 0) ? (int) $val : null;
    }

    public function findShopCartIdByCrmId(int $crmCartId): ?int
    {
        if (
            $crmCartId <= 0
            || !$this->canAccessShop()
            || !$this->schema->hasColumn(self::shopCartsTable(), 'crm_cart_id')
        ) {
            return null;
        }
        $stmt = $this->schema->pdoForTable(self::shopCartsTable())->prepare(
            self::SELECT_ID_PREFIX . self::shopCartsTable() . '` WHERE `crm_cart_id` = :cid LIMIT 1'
        );
        $stmt->execute([':cid' => $crmCartId]);
        $val = $stmt->fetchColumn();

        return ($val !== false && (int) $val > 0) ? (int) $val : null;
    }

    /** @param array<string, mixed> $data */
    public function upsertCrmCartHeader(array $data, ?int $existingCrmCartId = null): int
    {
        return $this->schema->upsertRow(self::crmCartsTable(), $data, $existingCrmCartId);
    }

    /** @param array<string, mixed> $data */
    public function updateShopCartHeader(int $shopCartId, array $data): int
    {
        return $this->schema->upsertRow(self::shopCartsTable(), $data, $shopCartId);
    }

    /** @param list<array<string, mixed>> $inventoryRows */
    public function replaceCrmCartInventory(int $crmCartId, array $inventoryRows, string $currency, int $ownerId): void
    {
        if ($crmCartId <= 0 || !$this->schema->tableExists(self::crmItemsTable())) {
            return;
        }
        $crmPdo = $this->schema->pdoForTable(self::crmItemsTable());
        $startedTx = !$crmPdo->inTransaction();
        if ($startedTx) {
            $crmPdo->beginTransaction();
        }
        try {
            $del = $crmPdo->prepare('DELETE FROM `' . self::crmItemsTable() . '` WHERE `record_id` = :rid');
            $del->execute([':rid' => $crmCartId]);

            foreach ($inventoryRows as $idx => $row) {
                $row['record_id'] = $crmCartId;
                $row['currency'] = $currency;
                $row['sort_order'] = $idx + 1;
                $row['created_by'] = $ownerId;
                $row['owner'] = $ownerId;
                $this->schema->upsertRow(self::crmItemsTable(), $row);
            }
            if ($startedTx) {
                $crmPdo->commit();
            }
        } catch (PDOException|InvalidArgumentException $e) {
            if ($startedTx && $crmPdo->inTransaction()) {
                $crmPdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Marks inactive active carts (`>= $inactivityMinutes`) as `abandoned` and returns their IDs for CRM sync.
     *
     * @return list<int>
     */
    public function promoteAbandonedCarts(int $inactivityMinutes = 45, int $limit = 100): array
    {
        if (!$this->canAccessShop() || !$this->schema->hasColumn(self::shopCartsTable(), 'last_activity_at')) {
            return [];
        }
        $shopPdo = $this->schema->pdoForTable(self::shopCartsTable());
        $safeLimit = max(1, min(500, $limit));
        $cutoff = gmdate('Y-m-d H:i:s', time() - (max(1, $inactivityMinutes) * 60));
        $saClause = $this->schema->hasColumn(self::shopCartsTable(), 'special_access')
            ? ' AND COALESCE(`special_access`, 1) = 1'
            : '';
        $stmt = $shopPdo->prepare(
            self::SELECT_ID_PREFIX . self::shopCartsTable() . '`'
            . " WHERE `cart_status` = 'active'{$saClause}"
            . ' AND `last_activity_at` IS NOT NULL AND `last_activity_at` <= :cutoff'
            . ' AND (`items_count` > 0 OR `user_id` IS NOT NULL OR `customer_email` IS NOT NULL)'
            . ' ORDER BY `last_activity_at` ASC LIMIT ' . $safeLimit
        );
        $stmt->execute([':cutoff' => $cutoff]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if ($ids === []) {
            return [];
        }

        $phs = implode(', ', array_fill(0, count($ids), '?'));
        $upd = $shopPdo->prepare(
            "UPDATE `" . self::shopCartsTable() . "` SET `cart_status` = 'abandoned' WHERE `id` IN ({$phs})"
        );
        $upd->execute($ids);

        return $ids;
    }

    /** @return list<int> */
    public function findUnsyncedIdentifiableCartIds(int $limit = 100): array
    {
        if (!$this->canAccessShop() || !$this->schema->hasColumn(self::shopCartsTable(), 'crm_cart_id')) {
            return [];
        }
        $safeLimit = max(1, min(500, $limit));
        $stmt = $this->schema->pdoForTable(self::shopCartsTable())->query(
            self::SELECT_ID_PREFIX . self::shopCartsTable() . '`'
            . ' WHERE (`crm_cart_id` IS NULL OR `crm_cart_id` = 0)'
            . ' AND COALESCE(`special_access`, 1) = 1'
            . ' AND (`items_count` > 0 OR `user_id` IS NOT NULL OR `customer_email` IS NOT NULL)'
            . ' ORDER BY `id` ASC LIMIT ' . $safeLimit
        );

        return $stmt !== false ? array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)) : [];
    }

    /** @param list<string> $wanted */
    private function intersectColumnSql(string $table, array $wanted): string
    {
        $existing = array_values(array_intersect($wanted, $this->schema->getColumns($table)));

        return implode(', ', array_map(static fn(string $c): string => '`' . $c . '`', $existing));
    }
}
