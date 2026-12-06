<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Coupons\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Checkout\Domain\Exception\ShopCheckoutException;
use App\Shared\Utils\JsonArrayHelper;
use DateTimeImmutable;
use Exception;
use PDO;
use PDOException;

/**
 * PDO repository collaborator handling transactional coupon quota locking,
 * per-customer redemption counting, and usage ledger persistence.
 */
final readonly class SqlShopCouponUsageLedgerRepository
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? AppTier::shop()->prefix();
    }

    public function countUsageByCustomer(int $couponId, ?int $customerId, ?string $customerEmail = null): int
    {
        $cleanEmail = $customerEmail !== null ? strtolower(trim($customerEmail)) : '';
        $hasCustomer = $customerId !== null && $customerId > 0;

        if ($hasCustomer && $cleanEmail !== '') {
            $combined = $this->queryCustomerUsageCount(
                'WHERE `coupon_id` = :cid AND (`customer_id` = :cust_id OR LOWER(`customer_email`) = :email)',
                [':cid' => $couponId, ':cust_id' => $customerId, ':email' => $cleanEmail],
                null
            );
            if ($combined !== null) {
                return $combined;
            }
        }

        if (!$hasCustomer) {
            return $cleanEmail === '' ? 0 : (int) $this->queryCustomerUsageCount(
                'WHERE `coupon_id` = :cid AND LOWER(`customer_email`) = :email',
                [':cid' => $couponId, ':email' => $cleanEmail],
                PHP_INT_MAX
            );
        }

        return (int) $this->queryCustomerUsageCount(
            'WHERE `coupon_id` = :cid AND `customer_id` = :cust_id',
            [':cid' => $couponId, ':cust_id' => $customerId],
            PHP_INT_MAX
        );
    }

    public function recordUsage(
        int $couponId,
        ?int $customerId,
        ?int $orderId,
        float $discountApplied,
        ?string $customerEmail = null
    ): void {
        $now = (new DateTimeImmutable())->format(self::DATETIME_FORMAT);
        $disc = round($discountApplied, 2);
        $email = $customerEmail !== null ? strtolower(trim($customerEmail)) : '';
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $this->lockAndVerifyCouponQuota($couponId, $customerId, $customerEmail);
            $couponsTable = $this->couponsTable();
            $usagesTable = $this->usagesTable();
            $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $couponsTable);
            $isModern = isset($cols['used_count']) || $cols === [];
            if ($isModern) {
                $update = $this->pdo->prepare(
                    "UPDATE `{$couponsTable}` SET `used_count` = `used_count` + 1 WHERE `id` = :id "
                    . 'AND `is_active` = 1 AND (`usage_limit_total` IS NULL OR `used_count` < `usage_limit_total`)'
                );
                $update->execute([':id' => $couponId]);
                if ($update->rowCount() !== 1) {
                    throw new ShopCheckoutException('Coupon usage limit has been reached.');
                }
                $stmt = $this->pdo->prepare(
                    "INSERT INTO `{$usagesTable}` "
                    . '(`coupon_id`, `customer_id`, `customer_email`, `order_id`, `discount_amount_gross`, `used_at`) '
                    . 'VALUES (:cid, :cust_id, :email, :oid, :disc, :used_at)'
                );
                $stmt->execute([
                    ':cid' => $couponId, ':cust_id' => $customerId, ':email' => $email,
                    ':oid' => $orderId ?? 0, ':disc' => $disc, ':used_at' => $now,
                ]);
            } else {
                $update = $this->pdo->prepare(
                    "UPDATE `{$couponsTable}` SET `usage_count` = `usage_count` + 1 WHERE `id` = :id "
                    . 'AND `is_active` = 1 AND (`usage_limit` IS NULL OR `usage_count` < `usage_limit`)'
                );
                $update->execute([':id' => $couponId]);
                if ($update->rowCount() !== 1) {
                    throw new ShopCheckoutException('Coupon usage limit has been reached.');
                }
                $stmt = $this->pdo->prepare(
                    "INSERT INTO `{$usagesTable}` "
                    . '(`coupon_id`, `customer_id`, `order_id`, `discount_applied`, `used_at`) '
                    . 'VALUES (:cid, :cust_id, :oid, :disc, :used_at)'
                );
                $stmt->execute([
                    ':cid' => $couponId, ':cust_id' => $customerId,
                    ':oid' => $orderId, ':disc' => $disc, ':used_at' => $now,
                ]);
            }
            if ($startedTx) {
                $this->pdo->commit();
            }
        } catch (Exception $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @param array<string, mixed> $params */
    private function queryCustomerUsageCount(string $whereClause, array $params, ?int $onFailure): ?int
    {
        try {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM `' . $this->usagesTable() . '` ' . $whereClause);
            $stmt->execute($params);

            return (int) $stmt->fetchColumn();
        } catch (PDOException $e) {
            error_log($e->getMessage());

            return $onFailure;
        }
    }

    private function lockAndVerifyCouponQuota(int $couponId, ?int $customerId, ?string $customerEmail): void
    {
        $couponsTable = $this->couponsTable();
        $isSqlite = ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $lock = $isSqlite ? '' : ' FOR UPDATE';
        try {
            $stmt = $this->pdo->prepare(
                'SELECT `id`, `usage_limit_per_user`, `conditions_json`, `is_active` '
                . "FROM `{$couponsTable}` WHERE `id` = :id LIMIT 1{$lock}"
            );
            $stmt->execute([':id' => $couponId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            $stmt = $this->pdo->prepare(
                'SELECT `id`, 0 AS `usage_limit_per_user`, `conditions_json`, `is_active` '
                . "FROM `{$couponsTable}` WHERE `id` = :id LIMIT 1{$lock}"
            );
            $stmt->execute([':id' => $couponId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        }
        if (!is_array($row) || empty($row['is_active'])) {
            throw new ShopCheckoutException('Coupon is no longer active.');
        }
        $cond = JsonArrayHelper::decode((string) ($row['conditions_json'] ?? '{}'));
        $perUserLimit = isset($cond['limit_per_customer'])
            ? (int) $cond['limit_per_customer']
            : (int) ($row['usage_limit_per_user'] ?? 0);
        if ($perUserLimit <= 0) {
            return;
        }
        $hasActor = ($customerId !== null && $customerId > 0)
            || ($customerEmail !== null && trim($customerEmail) !== '');
        if (!$hasActor || $this->countUsageByCustomer($couponId, $customerId, $customerEmail) >= $perUserLimit) {
            throw new ShopCheckoutException('Coupon per-customer usage limit has been reached.');
        }
    }

    private function couponsTable(): string
    {
        return $this->tablePrefix . 'mod_coupons_records';
    }

    private function usagesTable(): string
    {
        return $this->tablePrefix . 'mod_coupon_usages_records';
    }
}
