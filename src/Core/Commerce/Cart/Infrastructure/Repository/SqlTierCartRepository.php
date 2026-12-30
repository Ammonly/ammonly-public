<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Cart\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Application\Service\DefaultCurrencyResolver;
use App\Core\Commerce\Cart\Domain\Model\Cart;
use App\Core\Commerce\Cart\Domain\Model\CartItem;
use App\Core\Commerce\Cart\Domain\Repository\CmsCartRepositoryInterface;
use App\Core\Tier\Application\Service\ActiveTierContext;
use DateTimeImmutable;
use PDO;

/**
 * PDO-backed MySQL repository implementation for customer shopping carts.
 *
 * @package App\Core\Commerce\Cart\Infrastructure\Repository
 */
final readonly class SqlTierCartRepository implements CmsCartRepositoryInterface
{
    private const string SQL_WHERE_ID = 'WHERE `id` = :id';
    private const string SQL_DATETIME_FMT = 'Y-m-d H:i:s';
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = ActiveTierContext::prefix($tablePrefix);
    }

    /**
     * {@inheritdoc}
     */
    public function findByToken(string $sessionToken): ?Cart
    {
        $stmt = $this->pdo->prepare(
            $this->selectCartSql() . 'WHERE `session_token` = :token AND `expires_at` > :now'
            . $this->activeCartClause() . ' LIMIT 1'
        );
        $stmt->execute([':token' => $sessionToken, ':now' => date(self::SQL_DATETIME_FMT)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrateCart($row) : null;
    }

    /**
     * {@inheritdoc}
     */
    public function findByUserId(int $userId): ?Cart
    {
        $stmt = $this->pdo->prepare(
            $this->selectCartSql() . 'WHERE `user_id` = :uid AND `expires_at` > :now'
            . $this->activeCartClause() . ' ORDER BY `id` DESC LIMIT 1'
        );
        $stmt->execute([':uid' => $userId, ':now' => date(self::SQL_DATETIME_FMT)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrateCart($row) : null;
    }

    private function selectCartSql(): string
    {
        return 'SELECT `id`, `session_token`, `user_id`, `currency`, `items_count`, '
            . '`total_net`, `total_gross`, `expires_at` '
            . 'FROM `' . $this->cartTable() . '` ';
    }

    private function cartTable(): string
    {
        return $this->tablePrefix . 'mod_cart_records';
    }

    private function activeCartClause(): string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->cartTable());
        $clause = '';
        if (isset($cols['cart_status'])) {
            $clause .= " AND (`cart_status` IS NULL OR `cart_status` = 'active')";
        }
        if (isset($cols['special_access'])) {
            $clause .= ' AND `special_access` = 1';
        }

        return $clause;
    }

    /**
     * {@inheritdoc}
     */
    public function save(Cart $cart): void
    {
        $expires = $cart->expiresAt
            ? $cart->expiresAt->format(self::SQL_DATETIME_FMT)
            : date(self::SQL_DATETIME_FMT, time() + 86400 * 30);

        if ($cart->id > 0) {
            $stmt = $this->pdo->prepare(
                'UPDATE `' . $this->cartTable() . '` SET '
                . '`user_id` = :uid, `currency` = :curr, `items_count` = :cnt, '
                . '`total_net` = :net, `total_gross` = :gross, `expires_at` = :exp '
                . self::SQL_WHERE_ID
            );
            $stmt->execute([
                ':uid'   => $cart->userId,
                ':curr'  => $cart->currency,
                ':cnt'   => $cart->itemsCount,
                ':net'   => $cart->totalNet,
                ':gross' => $cart->totalGross,
                ':exp'   => $expires,
                ':id'    => $cart->id,
            ]);
            return;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO `' . $this->cartTable() . '` '
            . '(`session_token`, `user_id`, `currency`, `items_count`, `total_net`, `total_gross`, `expires_at`) '
            . 'VALUES (:token, :uid, :curr, :cnt, :net, :gross, :exp)'
        );
        $stmt->execute([
            ':token' => $cart->sessionToken,
            ':uid'   => $cart->userId,
            ':curr'  => $cart->currency,
            ':cnt'   => $cart->itemsCount,
            ':net'   => $cart->totalNet,
            ':gross' => $cart->totalGross,
            ':exp'   => $expires,
        ]);
        $cart->id = (int) $this->pdo->lastInsertId();
    }

    /**
     * {@inheritdoc}
     */
    public function addItem(Cart $cart, CartItem $item): CartItem
    {
        $snapshot = !empty($item->attributesSnapshot) ? json_encode($item->attributesSnapshot) : null;

        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->tablePrefix}mod_cart_items_records` "
            . '(`cart_id`, `item_type`, `product_id`, `variant_id`, `service_id`, `item_name`, '
            . '`sku`, `unit_price_net`, `unit_price_gross`, `tax_rate`, `quantity`, `total_gross`, '
            . '`attributes_snapshot`) '
            . 'VALUES (:cid, :type, :pid, :vid, :sid, :name, :sku, :net, :gross, :tax, :qty, :tot, :snap)'
        );
        $stmt->execute([
            ':cid'   => $cart->id,
            ':type'  => $item->itemType,
            ':pid'   => $item->productId,
            ':vid'   => $item->variantId,
            ':sid'   => $item->serviceId,
            ':name'  => $item->itemName,
            ':sku'   => $item->sku,
            ':net'   => $item->unitPriceNet,
            ':gross' => $item->unitPriceGross,
            ':tax'   => $item->taxRate,
            ':qty'   => $item->quantity,
            ':tot'   => $item->totalGross,
            ':snap'  => $snapshot,
        ]);

        $item->id = (int) $this->pdo->lastInsertId();
        $cart->items[] = $item;
        $cart->recalculateTotals();
        $this->save($cart);

        return $item;
    }

    /**
     * {@inheritdoc}
     */
    public function updateItem(CartItem $item): void
    {
        $snapshot = !empty($item->attributesSnapshot) ? json_encode($item->attributesSnapshot) : null;
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->tablePrefix}mod_cart_items_records` "
            . 'SET `unit_price_net` = :net, `unit_price_gross` = :gross, `quantity` = :qty, '
            . '`total_gross` = :tot, `attributes_snapshot` = :snap '
            . self::SQL_WHERE_ID
        );
        $stmt->execute([
            ':net'   => $item->unitPriceNet,
            ':gross' => $item->unitPriceGross,
            ':qty'   => $item->quantity,
            ':tot'   => $item->totalGross,
            ':snap'  => $snapshot,
            ':id'    => $item->id,
        ]);
    }

    /**
     * {@inheritdoc}
     */
    public function removeItem(int $cartId, int $itemId): void
    {
        $stmt = $this->pdo->prepare(
            "DELETE FROM `{$this->tablePrefix}mod_cart_items_records` WHERE `id` = :id AND `cart_id` = :cid"
        );
        $stmt->execute([':id' => $itemId, ':cid' => $cartId]);
    }

    /**
     * {@inheritdoc}
     */
    public function clear(int $cartId): void
    {
        $stmt = $this->pdo->prepare(
            "DELETE FROM `{$this->tablePrefix}mod_cart_items_records` WHERE `cart_id` = :cid"
        );
        $stmt->execute([':cid' => $cartId]);

        $upd = $this->pdo->prepare(
            'UPDATE `' . $this->cartTable() . '` SET `items_count` = 0, `total_net` = 0.00, `total_gross` = 0.00 '
            . self::SQL_WHERE_ID
        );
        $upd->execute([':id' => $cartId]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateCart(array $row): Cart
    {
        $id = (int) $row['id'];
        $expires = !empty($row['expires_at']) ? new DateTimeImmutable((string) $row['expires_at']) : null;

        $rawCurrency = trim((string) ($row['currency'] ?? ''));

        $cart = new Cart(
            id: $id,
            sessionToken: (string) $row['session_token'],
            userId: isset($row['user_id']) ? (int) $row['user_id'] : null,
            currency: $rawCurrency !== ''
                ? $rawCurrency
                : DefaultCurrencyResolver::resolve($this->pdo, $this->tablePrefix),
            itemsCount: (int) ($row['items_count'] ?? 0),
            totalNet: (float) ($row['total_net'] ?? 0.00),
            totalGross: (float) ($row['total_gross'] ?? 0.00),
            expiresAt: $expires,
            items: []
        );

        $cart->items = $this->loadItems($id);

        return $cart;
    }

    /**
     * @return list<CartItem>
     */
    private function loadItems(int $cartId): array
    {
        $productsTable = "{$this->tablePrefix}mod_products_records";
        $prodCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $productsTable);
        $digitalSql = isset($prodCols['is_digital_or_custom'])
            ? 'COALESCE(p.`is_digital_or_custom`, 0) AS `product_is_digital`'
            : '0 AS `product_is_digital`';
        $parcelSql = isset($prodCols['parcel_size'])
            ? 'p.`parcel_size` AS `product_parcel_size`'
            : 'NULL AS `product_parcel_size`';

        $stmt = $this->pdo->prepare(
            'SELECT i.`id`, i.`cart_id`, i.`item_type`, i.`product_id`, i.`variant_id`, i.`service_id`, '
            . 'i.`item_name`, i.`sku`, i.`unit_price_net`, i.`unit_price_gross`, i.`tax_rate`, '
            . 'i.`quantity`, i.`total_gross`, i.`attributes_snapshot`, '
            . 'p.`thumbnail_url` AS `product_thumbnail`, v.`thumbnail_url` AS `variant_thumbnail`, '
            . $digitalSql . ', ' . $parcelSql . ' '
            . "FROM `{$this->tablePrefix}mod_cart_items_records` i "
            . "LEFT JOIN `{$productsTable}` p ON p.`id` = i.`product_id` "
            . "LEFT JOIN `{$this->tablePrefix}mod_product_variants_records` v ON v.`id` = i.`variant_id` "
            . 'WHERE i.`cart_id` = :cid ORDER BY i.`id` ASC'
        );
        $stmt->execute([':cid' => $cartId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->hydrateCartItem($row, $cartId);
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateCartItem(array $row, int $cartId): CartItem
    {
        $rawSnap = !empty($row['attributes_snapshot'])
            ? json_decode((string) $row['attributes_snapshot'], true)
            : [];
        $snapshot = is_array($rawSnap) ? $rawSnap : [];
        $thumb = $row['variant_thumbnail'] ?? $row['product_thumbnail'] ?? null;
        $parcelSize = strtolower(trim((string) ($row['product_parcel_size'] ?? '')));
        $isDigital = !empty($row['product_is_digital']) || $parcelSize === 'electronic';

        return new CartItem(
            id: (int) $row['id'],
            cartId: $cartId,
            itemType: (string) $row['item_type'],
            productId: $this->nullableInt($row['product_id'] ?? null),
            variantId: $this->nullableInt($row['variant_id'] ?? null),
            serviceId: $this->nullableInt($row['service_id'] ?? null),
            itemName: (string) $row['item_name'],
            sku: isset($row['sku']) ? (string) $row['sku'] : null,
            unitPriceNet: (float) $row['unit_price_net'],
            unitPriceGross: (float) $row['unit_price_gross'],
            taxRate: (float) $row['tax_rate'],
            quantity: (int) $row['quantity'],
            totalGross: (float) $row['total_gross'],
            attributesSnapshot: $snapshot,
            thumbnailUrl: $thumb ? (string) $thumb : null,
            isDigitalOrCustom: $isDigital
        );
    }

    private function nullableInt(mixed $val): ?int
    {
        return $val !== null ? (int) $val : null;
    }
}
