<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Coupons\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Checkout\Domain\Exception\ShopCheckoutException;
use App\Modules\Shop\Coupons\Domain\Model\Coupon;
use App\Modules\Shop\Coupons\Domain\Repository\ShopCouponRepositoryInterface;
use DateTimeImmutable;
use PDO;
use PDOException;

/**
 * SQL PDO implementation of coupon repository and usage ledger.
 *
 * @package App\Modules\Shop\Coupons\Infrastructure\Repository
 */
final readonly class SqlShopCouponRepository implements ShopCouponRepositoryInterface
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';
    private const string ORDER_BY_PAGINATED = 'ORDER BY `id` DESC LIMIT :limit OFFSET :offset';
    private const string SELECT_USAGE_COUNT = 'SELECT COUNT(*) FROM `s_mod_coupon_usages_records` ';
    private const string SELECT_COUPONS =
        'SELECT `id`, `code`, `name`, `discount_type`, `discount_value`, `min_order_gross`, '
        . '`max_discount_cap`, `usage_limit_total`, `usage_limit_per_user`, `used_count`, '
        . '`valid_from`, `valid_to`, `exclude_discounted`, `conditions_json`, `is_public`, `is_active`, '
        . '`created_at`, `updated_at` FROM `s_mod_coupons_records` ';
    private const string SELECT_COUPONS_LEGACY =
        'SELECT `id`, `code`, `description`, `discount_type`, `discount_value`, `min_order_amount`, '
        . '`max_discount_amount`, `usage_limit`, `usage_count`, `valid_from`, `valid_to`, `is_active`, '
        . '`conditions_json`, `created_at`, `updated_at` FROM `s_mod_coupons_records` ';

    public function __construct(
        private PDO $pdo
    ) {
    }

    public function findByCode(string $code): ?Coupon
    {
        $clean = trim($code);
        try {
            $stmt = $this->pdo->prepare(self::SELECT_COUPONS . 'WHERE UPPER(`code`) = UPPER(:code) LIMIT 1');
            $stmt->execute([':code' => $clean]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            $stmt = $this->pdo->prepare(self::SELECT_COUPONS_LEGACY . 'WHERE UPPER(`code`) = UPPER(:code) LIMIT 1');
            $stmt->execute([':code' => $clean]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        return $row !== false ? Coupon::fromRow($row) : null;
    }

    public function findById(int $id): ?Coupon
    {
        try {
            $stmt = $this->pdo->prepare(self::SELECT_COUPONS . 'WHERE `id` = :id LIMIT 1');
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            $stmt = $this->pdo->prepare(self::SELECT_COUPONS_LEGACY . 'WHERE `id` = :id LIMIT 1');
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        }
        return $row !== false ? Coupon::fromRow($row) : null;
    }

    /** @return list<Coupon> */
    public function findAll(int $limit = 50, int $offset = 0): array
    {
        try {
            $stmt = $this->pdo->prepare(self::SELECT_COUPONS . self::ORDER_BY_PAGINATED);
        } catch (PDOException) {
            $stmt = $this->pdo->prepare(self::SELECT_COUPONS_LEGACY . self::ORDER_BY_PAGINATED);
        }
        try {
            $stmt->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
            $stmt->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            $stmt = $this->pdo->prepare(self::SELECT_COUPONS_LEGACY . self::ORDER_BY_PAGINATED);
            $stmt->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
            $stmt->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        return array_values(array_map(static fn(array $r): Coupon => Coupon::fromRow($r), $rows));
    }

    public function countAll(): int
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM `s_mod_coupons_records`');
        return (int) $stmt->fetchColumn();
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

    /** @param array<string, mixed> $params */
    private function queryCustomerUsageCount(string $whereClause, array $params, ?int $onFailure): ?int
    {
        try {
            $stmt = $this->pdo->prepare(self::SELECT_USAGE_COUNT . $whereClause);
            $stmt->execute($params);

            return (int) $stmt->fetchColumn();
        } catch (PDOException $e) {
            error_log($e->getMessage());

            return $onFailure;
        }
    }

    public function countUsagesByActor(int $couponId, ?int $customerId, ?string $customerEmail = null): int
    {
        return $this->countUsageByCustomer($couponId, $customerId, $customerEmail);
    }

    public function countRedemptionsByCustomer(int $couponId, ?int $customerId, ?string $customerEmail = null): int
    {
        return $this->countUsageByCustomer($couponId, $customerId, $customerEmail);
    }

    public function recordUsage(
        int $couponId, ?int $customerId, ?int $orderId, float $discountApplied, ?string $customerEmail = null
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
            $cols = \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::getTableColumns(
                $this->pdo,
                's_mod_coupons_records'
            );
            $isModern = isset($cols['used_count']) || $cols === [];
            if ($isModern) {
                $update = $this->pdo->prepare(
                    'UPDATE `s_mod_coupons_records` SET `used_count` = `used_count` + 1 WHERE `id` = :id '
                    . 'AND `is_active` = 1 AND (`usage_limit_total` IS NULL OR `used_count` < `usage_limit_total`)'
                );
                $update->execute([':id' => $couponId]);
                if ($update->rowCount() !== 1) {
                    throw new ShopCheckoutException('Coupon usage limit has been reached.');
                }
                $stmt = $this->pdo->prepare(
                    'INSERT INTO `s_mod_coupon_usages_records` '
                    . '(`coupon_id`, `customer_id`, `customer_email`, `order_id`, `discount_amount_gross`, `used_at`) '
                    . 'VALUES (:cid, :cust_id, :email, :oid, :disc, :used_at)'
                );
                $stmt->execute([
                    ':cid' => $couponId, ':cust_id' => $customerId, ':email' => $email,
                    ':oid' => $orderId ?? 0, ':disc' => $disc, ':used_at' => $now,
                ]);
            } else {
                $update = $this->pdo->prepare(
                    'UPDATE `s_mod_coupons_records` SET `usage_count` = `usage_count` + 1 WHERE `id` = :id '
                    . 'AND `is_active` = 1 AND (`usage_limit` IS NULL OR `usage_count` < `usage_limit`)'
                );
                $update->execute([':id' => $couponId]);
                if ($update->rowCount() !== 1) {
                    throw new ShopCheckoutException('Coupon usage limit has been reached.');
                }
                $stmt = $this->pdo->prepare(
                    'INSERT INTO `s_mod_coupon_usages_records` '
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
        } catch (\Exception $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function lockAndVerifyCouponQuota(int $couponId, ?int $customerId, ?string $customerEmail): void
    {
        $isSqlite = ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $lock = $isSqlite ? '' : ' FOR UPDATE';
        try {
            $stmt = $this->pdo->prepare(
                'SELECT `id`, `usage_limit_per_user`, `conditions_json`, `is_active` '
                . "FROM `s_mod_coupons_records` WHERE `id` = :id LIMIT 1{$lock}"
            );
            $stmt->execute([':id' => $couponId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            $stmt = $this->pdo->prepare(
                'SELECT `id`, 0 AS `usage_limit_per_user`, `conditions_json`, `is_active` '
                . "FROM `s_mod_coupons_records` WHERE `id` = :id LIMIT 1{$lock}"
            );
            $stmt->execute([':id' => $couponId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        }
        if (!is_array($row) || empty($row['is_active'])) {
            throw new ShopCheckoutException('Coupon is no longer active.');
        }
        $cond = \App\Shared\Utils\JsonArrayHelper::decode((string) ($row['conditions_json'] ?? '{}'));
        $perUserLimit = isset($cond['limit_per_customer'])
            ? (int) $cond['limit_per_customer']
            : (int) ($row['usage_limit_per_user'] ?? 0);
        if ($perUserLimit <= 0) {
            return;
        }
        $hasActor = ($customerId !== null && $customerId > 0)
            || ($customerEmail !== null && trim($customerEmail) !== '');
        if (!$hasActor || $this->countRedemptionsByCustomer($couponId, $customerId, $customerEmail) >= $perUserLimit) {
            throw new ShopCheckoutException('Coupon per-customer usage limit has been reached.');
        }
    }

    /** @param array<string, mixed> $data */
    public function save(array $data): int
    {
        $p = $this->normalizeWritePayload($data);
        $isActive = (!array_key_exists('is_active', $data) || !empty($data['is_active'])) ? 1 : 0;

        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO `s_mod_coupons_records` (`code`, `name`, `discount_type`, `discount_value`, '
                . '`min_order_gross`, `max_discount_cap`, `usage_limit_total`, `usage_limit_per_user`, `used_count`, '
                . '`valid_from`, `valid_to`, `exclude_discounted`, `conditions_json`, `is_public`, `is_active`, '
                . '`created_at`, `updated_at`) VALUES (:code, :name, :type, :val, :min, :max, :limit, :per_user, 0, '
                . ':vfrom, :vto, :excl, :cond, :pub, :act, :now, :now)'
            );
            $stmt->execute([
                ':code' => $p['code'], ':name' => $p['name'], ':type' => $p['type'], ':val' => $p['val'],
                ':min' => $p['min'], ':max' => $p['max'], ':limit' => $p['limit'], ':per_user' => $p['per_user'],
                ':vfrom' => $p['vfrom'], ':vto' => $p['vto'], ':excl' => $p['excl'], ':cond' => $p['cond'],
                ':pub' => $p['pub'], ':act' => $isActive, ':now' => $p['now'],
            ]);
        } catch (PDOException) {
            $stmt = $this->pdo->prepare(
                'INSERT INTO `s_mod_coupons_records` (`code`, `description`, `discount_type`, `discount_value`, '
                . '`min_order_amount`, `max_discount_amount`, `usage_limit`, `usage_count`, `valid_from`, `valid_to`, '
                . '`is_active`, `conditions_json`, `created_at`, `updated_at`) '
                . 'VALUES (:code, :desc, :type, :val, :min, :max, :limit, 0, :vfrom, :vto, :act, :cond, :now, :now)'
            );
            $stmt->execute([
                ':code' => $p['code'], ':desc' => $p['desc'], ':type' => $p['type'], ':val' => $p['val'],
                ':min' => $p['min'], ':max' => $p['max'], ':limit' => $p['limit'], ':vfrom' => $p['vfrom'],
                ':vto' => $p['vto'], ':act' => $isActive, ':cond' => $p['cond'], ':now' => $p['now'],
            ]);
        }

        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string, mixed> $data */
    public function update(int $id, array $data): bool
    {
        $p = $this->normalizeWritePayload($data);
        $isActive = !empty($data['is_active']) ? 1 : 0;

        try {
            $stmt = $this->pdo->prepare(
                'UPDATE `s_mod_coupons_records` SET `code` = :code, `name` = :name, `discount_type` = :type, '
                . '`discount_value` = :val, `min_order_gross` = :min, `max_discount_cap` = :max, '
                . '`usage_limit_total` = :limit, `usage_limit_per_user` = :per_user, `exclude_discounted` = :excl, '
                . '`valid_from` = :vfrom, `valid_to` = :vto, `is_public` = :pub, '
                . '`is_active` = :act, `conditions_json` = :cond, `updated_at` = :now WHERE `id` = :id'
            );
            return $stmt->execute([
                ':id' => $id, ':code' => $p['code'], ':name' => $p['name'], ':type' => $p['type'],
                ':val' => $p['val'], ':min' => $p['min'], ':max' => $p['max'], ':limit' => $p['limit'],
                ':per_user' => $p['per_user'], ':excl' => $p['excl'],
                ':vfrom' => $p['vfrom'], ':vto' => $p['vto'], ':pub' => $p['pub'],
                ':act' => $isActive, ':cond' => $p['cond'], ':now' => $p['now'],
            ]);
        } catch (PDOException) {
            $stmt = $this->pdo->prepare(
                'UPDATE `s_mod_coupons_records` SET `code` = :code, `description` = :desc, `discount_type` = :type, '
                . '`discount_value` = :val, `min_order_amount` = :min, `max_discount_amount` = :max, '
                . '`usage_limit` = :limit, `valid_from` = :vfrom, `valid_to` = :vto, `is_active` = :act, '
                . '`conditions_json` = :cond, `updated_at` = :now WHERE `id` = :id'
            );
            return $stmt->execute([
                ':id' => $id, ':code' => $p['code'], ':desc' => $p['desc'], ':type' => $p['type'],
                ':val' => $p['val'], ':min' => $p['min'], ':max' => $p['max'], ':limit' => $p['limit'],
                ':vfrom' => $p['vfrom'], ':vto' => $p['vto'], ':act' => $isActive,
                ':cond' => $p['cond'], ':now' => $p['now'],
            ]);
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function normalizeWritePayload(array $data): array
    {
        $name = trim((string) ($data['name'] ?? $data['description'] ?? ''));
        $rawMax = $data['max_discount_cap'] ?? $data['max_discount_amount'] ?? null;
        $rawLimit = $data['usage_limit_total'] ?? $data['usage_limit'] ?? null;
        $cond = (isset($data['conditions']) && is_array($data['conditions']))
            ? json_encode($data['conditions'], JSON_UNESCAPED_UNICODE) : null;

        return [
            'code' => strtoupper(trim((string) $data['code'])), 'name' => $name,
            'desc' => $name !== '' ? $name : null,
            'type' => (string) ($data['discount_type'] ?? Coupon::TYPE_PERCENTAGE),
            'val' => (float) ($data['discount_value'] ?? 0.0),
            'min' => (float) ($data['min_order_gross'] ?? $data['min_order_amount'] ?? 0.0),
            'max' => $rawMax !== null ? (float) $rawMax : null,
            'limit' => $rawLimit !== null ? (int) $rawLimit : null,
            'per_user' => isset($data['usage_limit_per_user']) ? (int) $data['usage_limit_per_user'] : 1,
            'vfrom' => !empty($data['valid_from']) ? (string) $data['valid_from'] : null,
            'vto' => !empty($data['valid_to']) ? (string) $data['valid_to'] : null,
            'excl' => !empty($data['exclude_discounted']) ? 1 : 0,
            'pub' => !empty($data['is_public']) ? 1 : 0, 'cond' => $cond,
            'now' => (new DateTimeImmutable())->format(self::DATETIME_FORMAT),
        ];
    }

    public function delete(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM `s_mod_coupons_records` WHERE `id` = :id');
        return $stmt->execute([':id' => $id]);
    }

    public function incrementAutoApplyRedemption(string $upperCode, float $discountGross): void
    {
        (new SqlShopAutoPromotionRepository($this->pdo))->incrementAutoApplyRedemption($upperCode, $discountGross);
    }

    /** @return ?array<string, mixed> */
    public function fetchActiveDefaultDiscountRow(): ?array
    {
        return (new SqlShopAutoPromotionRepository($this->pdo))->fetchActiveDefaultDiscountRow();
    }

    /** @return list<array<string, mixed>> */
    public function fetchActiveAutoApplyCouponRows(string $nowStr): array
    {
        return (new SqlShopAutoPromotionRepository($this->pdo))->fetchActiveAutoApplyCouponRows($nowStr);
    }
}
