<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Cart\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Content\Settings\Application\Service\CmsCurrencyService;
use App\Core\Tier\Application\Service\ActiveTierContext;
use App\Core\Commerce\Cart\Domain\Model\CartItem;
use PDO;

/**
 * PDO persistence repository for eWallet accounts/ledgers, Gift Cards, `#89` default catalog discount lookup,
 * Save-for-Later items, and bulk SKU lookup.
 */
final readonly class SqlTierCartWalletAndSavedRepository
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? ActiveTierContext::prefix();
    }

    public function hasWalletSchema(): bool
    {
        return SqlTableSchemaHelper::getTableColumns($this->pdo, $this->accountsTable()) !== [];
    }

    /** @return ?array<string, mixed> */
    public function fetchWalletAccountRow(int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT `available_balance_gross`, `escrow_balance_gross`, `loyalty_points`, `currency` '
            . 'FROM `' . $this->accountsTable() . '` WHERE `user_id` = :uid LIMIT 1'
        );
        $stmt->execute([':uid' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function ensureWalletRow(int $userId, ?string $currency = null): void
    {
        $accountsTable = $this->accountsTable();
        $chk = $this->pdo->prepare("SELECT `id` FROM `{$accountsTable}` WHERE `user_id` = :u LIMIT 1");
        $chk->execute([':u' => $userId]);
        if ($chk->fetchColumn() !== false) {
            return;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $accountsTable);
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $ignore = $driver === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
        if (isset($cols['currency'])) {
            $cur = ($currency !== null && trim($currency) !== '')
                ? strtoupper(trim($currency))
                : (new CmsCurrencyService($this->pdo))->resolveBaseCurrencyCode();
            $this->pdo->prepare("{$ignore} INTO `{$accountsTable}` (`user_id`, `currency`) VALUES (:u, :cur)")
                ->execute([':u' => $userId, ':cur' => $cur]);

            return;
        }
        $this->pdo->prepare("{$ignore} INTO `{$accountsTable}` (`user_id`) VALUES (:u)")
            ->execute([':u' => $userId]);
    }

    public function insertLedgerAndCreditBalance(
        int $userId,
        ?int $orderId,
        string $entryType,
        bool $isImmediate,
        float $amt,
        int $points,
        string $unlocksAt
    ): void {
        $this->ensureWalletRow($userId);
        $status = $isImmediate ? 'available' : 'escrow';
        $ins = $this->pdo->prepare(
            "INSERT INTO `{$this->tablePrefix}mod_ewallet_ledger_records` "
            . '(`user_id`, `order_id`, `entry_type`, `status`, `amount_gross`, `points_delta`, `unlocks_at`) '
            . 'VALUES (:uid, :oid, :type, :st, :amt, :pts, :unl)'
        );
        $ins->execute([
            ':uid' => $userId, ':oid' => $orderId, ':type' => $entryType,
            ':st' => $status, ':amt' => $amt, ':pts' => $points, ':unl' => $unlocksAt,
        ]);

        if ($isImmediate) {
            $upd = $this->pdo->prepare(
                $this->updateAccountsPrefixSql()
                . '`available_balance_gross` = `available_balance_gross` + :amt, '
                . '`loyalty_points` = `loyalty_points` + :pts WHERE `user_id` = :uid'
            );
            $upd->execute([':amt' => $amt, ':pts' => $points, ':uid' => $userId]);
            return;
        }

        $upd = $this->pdo->prepare(
            $this->updateAccountsPrefixSql()
            . '`escrow_balance_gross` = `escrow_balance_gross` + :amt WHERE `user_id` = :uid'
        );
        $upd->execute([':amt' => $amt, ':uid' => $userId]);
    }

    public function releaseDueEscrowRows(int $userId, string $nowStr): int
    {
        return (new SqlTierEwalletEscrowAndGiftCardRepository($this->pdo, $this->tablePrefix))
            ->releaseDueEscrowRows($userId, $nowStr, $this->ensureWalletRow(...));
    }

    public function voidOrderEscrowRows(int $orderId): int
    {
        return (new SqlTierEwalletEscrowAndGiftCardRepository($this->pdo, $this->tablePrefix))
            ->voidOrderEscrowRows($orderId, $this->hasWalletSchema());
    }

    public function releaseAllDueEscrowRows(string $nowStr): int
    {
        if (!$this->hasWalletSchema()) {
            return 0;
        }
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT `user_id` FROM `{$this->tablePrefix}mod_ewallet_ledger_records` "
            . "WHERE `status` = 'escrow' AND `unlocks_at` <= :now LIMIT 100"
        );
        $stmt->execute([':now' => $nowStr]);
        $released = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $uid) {
            $released += $this->releaseDueEscrowRows((int) $uid, $nowStr);
        }

        return $released;
    }

    /** @return ?array<string, mixed> */
    public function consumeGiftCardRow(string $code, string $nowStr): ?array
    {
        return (new SqlTierEwalletEscrowAndGiftCardRepository($this->pdo, $this->tablePrefix))
            ->consumeGiftCardRow($code, $nowStr);
    }

    public function debitWalletAndRecordRedemption(int $userId, float $debit, ?int $orderId): bool
    {
        $upd = $this->pdo->prepare(
            $this->updateAccountsPrefixSql()
            . '`available_balance_gross` = `available_balance_gross` - :amt '
            . 'WHERE `user_id` = :uid AND `available_balance_gross` >= :amt2'
        );
        $upd->execute([':amt' => $debit, ':uid' => $userId, ':amt2' => $debit]);
        if ($upd->rowCount() !== 1) {
            return false;
        }
        $ins = $this->pdo->prepare(
            "INSERT INTO `{$this->tablePrefix}mod_ewallet_ledger_records` "
            . '(`user_id`, `order_id`, `entry_type`, `status`, `amount_gross`) '
            . "VALUES (:uid, :oid, 'redemption', 'redeemed', :amt)"
        );
        $ins->execute([':uid' => $userId, ':oid' => $orderId, ':amt' => -$debit]);

        return true;
    }

    /** @return ?array<string, mixed> */
    public function fetchActiveDefaultDiscountRow(): ?array
    {
        $discountsTable = $this->tablePrefix . 'mod_discounts_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $discountsTable);
        if (!isset($cols['discount_type'], $cols['discount_value'])) {
            return null;
        }
        $activeCond = isset($cols['is_active']) ? ' AND `is_active` = 1' : '';
        $stmt = $this->pdo->query(
            "SELECT `discount_code`, `discount_name`, `discount_type`, `discount_value` FROM `{$discountsTable}` "
            . "WHERE `is_default` = 1{$activeCond} AND `special_access` = 1 "
            . 'ORDER BY `discount_value` DESC LIMIT 1'
        );
        $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;

        return is_array($row) ? $row : null;
    }

    public function hasSavedItemsTable(): bool
    {
        return SqlTableSchemaHelper::getTableColumns($this->pdo, $this->savedItemsTable()) !== [];
    }

    public function insertSavedCartItem(string $sessionToken, ?int $userId, CartItem $item): void
    {
        $savedTable = $this->savedItemsTable();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $savedTable);
        $hasSnap = isset($cols['attributes_snapshot']);
        $snapCol = $hasSnap ? ', `attributes_snapshot`' : '';
        $snapVal = $hasSnap ? ', :snap' : '';
        $params = [
            ':tok' => $sessionToken, ':uid' => $userId, ':type' => $item->itemType,
            ':pid' => $item->productId, ':vid' => $item->variantId, ':sid' => $item->serviceId,
            ':name' => $item->itemName, ':sku' => $item->sku,
            ':gross' => $item->unitPriceGross, ':qty' => $item->quantity,
        ];
        if ($hasSnap) {
            $params[':snap'] = $item->attributesSnapshot !== [] ? json_encode($item->attributesSnapshot) : null;
        }
        $ins = $this->pdo->prepare(
            "INSERT INTO `{$savedTable}` "
            . '(`session_token`, `user_id`, `item_type`, `product_id`, `variant_id`, `service_id`, '
            . "`item_name`, `sku`, `unit_price_gross`, `quantity`{$snapCol}) "
            . "VALUES (:tok, :uid, :type, :pid, :vid, :sid, :name, :sku, :gross, :qty{$snapVal})"
        );
        $ins->execute($params);
    }

    /** @return ?array<string, mixed> */
    public function fetchSavedCartItemRow(int $savedId): ?array
    {
        $savedTable = $this->savedItemsTable();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $savedTable);
        if ($cols === [] || $savedId <= 0) {
            return null;
        }
        $snapSel = isset($cols['attributes_snapshot']) ? ', `attributes_snapshot`' : '';
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `session_token`, `user_id`, `item_type`, `product_id`, `variant_id`, '
            . "`service_id`, `quantity`{$snapSel} FROM `{$savedTable}` "
            . 'WHERE `id` = :id AND `special_access` = 1 LIMIT 1'
        );
        $stmt->execute([':id' => $savedId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function deleteSavedCartItem(int $savedId): void
    {
        $del = $this->pdo->prepare('DELETE FROM `' . $this->savedItemsTable() . '` WHERE `id` = :id');
        $del->execute([':id' => $savedId]);
    }

    /** @return list<array<string, mixed>> */
    public function fetchSavedItemsForActor(string $sessionToken, ?int $userId): array
    {
        if (!$this->hasSavedItemsTable() || (($userId === null || $userId <= 0) && $sessionToken === '')) {
            return [];
        }
        $select = 'SELECT `id`, `item_type`, `item_name`, `sku`, `unit_price_gross`, `quantity` '
            . 'FROM `' . $this->savedItemsTable() . '` ';
        if ($userId !== null && $userId > 0) {
            if ($sessionToken !== '') {
                $stmt = $this->pdo->prepare(
                    $select . 'WHERE (`user_id` = :uid OR (`user_id` IS NULL AND `session_token` = :tok)) '
                    . 'AND `special_access` = 1 ORDER BY `id` DESC'
                );
                $stmt->execute([':uid' => $userId, ':tok' => $sessionToken]);
            } else {
                $stmt = $this->pdo->prepare(
                    $select . 'WHERE `user_id` = :uid AND `special_access` = 1 ORDER BY `id` DESC'
                );
                $stmt->execute([':uid' => $userId]);
            }
        } else {
            $stmt = $this->pdo->prepare(
                $select . 'WHERE `user_id` IS NULL AND `session_token` = :tok '
                . 'AND `special_access` = 1 ORDER BY `id` DESC'
            );
            $stmt->execute([':tok' => $sessionToken]);
        }

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array{0: int, 1: ?int} */
    public function findProductOrVariantBySku(string $sku): array
    {
        $variantsTable = $this->tablePrefix . 'mod_product_variants_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $variantsTable) !== []) {
            $vStmt = $this->pdo->prepare(
                "SELECT `product_id`, `id` FROM `{$variantsTable}` "
                . 'WHERE UPPER(`variant_sku`) = :sku AND `special_access` = 1 LIMIT 1'
            );
            $vStmt->execute([':sku' => $sku]);
            $vRow = $vStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($vRow)) {
                return [(int) $vRow['product_id'], (int) $vRow['id']];
            }
        }
        $productsTable = $this->tablePrefix . 'mod_products_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $productsTable) !== []) {
            $pStmt = $this->pdo->prepare(
                "SELECT `id` FROM `{$productsTable}` "
                . 'WHERE UPPER(`sku`) = :sku AND `is_for_sale` = 1 AND `special_access` = 1 LIMIT 1'
            );
            $pStmt->execute([':sku' => $sku]);
            $pid = (int) ($pStmt->fetchColumn() ?: 0);
            if ($pid > 0) {
                return [$pid, null];
            }
        }

        return [0, null];
    }

    public function restoreCancelledOrderStockAndCredit(int $orderId): void
    {
        (new SqlTierEwalletEscrowAndGiftCardRepository($this->pdo, $this->tablePrefix))
            ->restoreCancelledOrderStockAndCredit($orderId);
    }

    private function accountsTable(): string
    {
        return $this->tablePrefix . 'mod_ewallet_accounts_records';
    }

    private function updateAccountsPrefixSql(): string
    {
        return 'UPDATE `' . $this->accountsTable() . '` SET ';
    }

    private function savedItemsTable(): string
    {
        return $this->tablePrefix . 'mod_saved_cart_items_records';
    }
}
