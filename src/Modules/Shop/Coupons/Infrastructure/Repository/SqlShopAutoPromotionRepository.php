<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Coupons\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Checkout\Domain\Exception\ShopCheckoutException;
use PDO;

/**
 * PDO repository collaborator for `#89` default discounts and budget-bounded `is_auto_apply = 1` promotions.
 */
final readonly class SqlShopAutoPromotionRepository
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? AppTier::shop()->prefix();
    }

    public function incrementAutoApplyRedemption(string $upperCode, float $discountGross): void
    {
        $couponsTable = $this->couponsTable();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $couponsTable);
        if ($upperCode === '' || $discountGross <= 0.0 || !isset($cols['is_auto_apply'], $cols['budget_used_gross'])) {
            return;
        }
        $chk = $this->pdo->prepare(
            "SELECT `id` FROM `{$couponsTable}` WHERE UPPER(`code`) = :code AND `is_auto_apply` = 1 LIMIT 1"
        );
        $chk->execute([':code' => $upperCode]);
        if ($chk->fetchColumn() === false) {
            return;
        }
        $amt = round($discountGross, 2);
        $upd = $this->pdo->prepare(
            "UPDATE `{$couponsTable}` "
            . 'SET `budget_used_gross` = COALESCE(`budget_used_gross`, 0) + :amt, '
            . '`used_count` = COALESCE(`used_count`, 0) + 1 '
            . 'WHERE UPPER(`code`) = :code AND `is_auto_apply` = 1 AND `is_active` = 1 '
            . 'AND (`budget_limit_gross` IS NULL OR COALESCE(`budget_used_gross`, 0) + :amt2 <= `budget_limit_gross`) '
            . 'AND (`usage_limit_total` IS NULL OR COALESCE(`used_count`, 0) < `usage_limit_total`)'
        );
        $upd->execute([':amt' => $amt, ':code' => $upperCode, ':amt2' => $amt]);
        if ($upd->rowCount() !== 1) {
            throw new ShopCheckoutException('Automatic promotion budget or usage limit has been reached.');
        }
    }

    /** @return ?array<string, mixed> */
    public function fetchActiveDefaultDiscountRow(): ?array
    {
        $discountsTable = $this->tablePrefix . 'mod_discounts_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $discountsTable);
        if (!isset($cols['discount_type'], $cols['discount_value'])) {
            return null;
        }
        $stmt = $this->pdo->query(
            "SELECT `discount_code`, `discount_name`, `discount_type`, `discount_value` FROM `{$discountsTable}` "
            . 'WHERE `is_default` = 1 AND `is_active` = 1 AND `special_access` = 1 '
            . 'ORDER BY `discount_value` DESC LIMIT 1'
        );
        $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;

        return is_array($row) ? $row : null;
    }

    /** @return list<array<string, mixed>> */
    public function fetchActiveAutoApplyCouponRows(string $nowStr): array
    {
        $couponsTable = $this->couponsTable();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $couponsTable);
        if (!isset($cols['is_auto_apply'])) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `code`, `name`, `discount_type`, `discount_value`, `min_order_gross`, `max_discount_cap`, '
            . '`usage_limit_total`, `used_count`, `valid_from`, `valid_to`, `exclude_discounted`, `conditions_json`, '
            . "`is_public`, `is_active`, `budget_limit_gross`, `budget_used_gross` FROM `{$couponsTable}` "
            . 'WHERE `is_auto_apply` = 1 AND `is_active` = 1 AND (`valid_from` IS NULL OR `valid_from` <= :n1) '
            . 'AND (`valid_to` IS NULL OR `valid_to` >= :n2) ORDER BY `min_order_gross` DESC'
        );
        $stmt->execute([':n1' => $nowStr, ':n2' => $nowStr]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function couponsTable(): string
    {
        return $this->tablePrefix . 'mod_coupons_records';
    }
}
