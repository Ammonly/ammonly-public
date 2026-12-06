<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Coupons\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Model\AppTier;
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
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? AppTier::shop()->prefix();
    }

    public function findByCode(string $code): ?Coupon
    {
        $clean = trim($code);
        try {
            $stmt = $this->pdo->prepare($this->selectCouponsSql() . 'WHERE UPPER(`code`) = UPPER(:code) LIMIT 1');
            $stmt->execute([':code' => $clean]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            $stmt = $this->pdo->prepare($this->selectCouponsLegacySql() . 'WHERE UPPER(`code`) = UPPER(:code) LIMIT 1');
            $stmt->execute([':code' => $clean]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        return $row !== false ? Coupon::fromRow($row) : null;
    }

    public function findById(int $id): ?Coupon
    {
        try {
            $stmt = $this->pdo->prepare($this->selectCouponsSql() . 'WHERE `id` = :id LIMIT 1');
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            $stmt = $this->pdo->prepare($this->selectCouponsLegacySql() . 'WHERE `id` = :id LIMIT 1');
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        }
        return $row !== false ? Coupon::fromRow($row) : null;
    }

    /** @return list<Coupon> */
    public function findAll(int $limit = 50, int $offset = 0): array
    {
        try {
            $stmt = $this->pdo->prepare($this->selectCouponsSql() . self::ORDER_BY_PAGINATED);
        } catch (PDOException) {
            $stmt = $this->pdo->prepare($this->selectCouponsLegacySql() . self::ORDER_BY_PAGINATED);
        }
        try {
            $stmt->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
            $stmt->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            $stmt = $this->pdo->prepare($this->selectCouponsLegacySql() . self::ORDER_BY_PAGINATED);
            $stmt->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
            $stmt->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        return array_values(array_map(static fn(array $r): Coupon => Coupon::fromRow($r), $rows));
    }

    public function countAll(): int
    {
        $quotedTable = SqlIdentifierValidator::quote($this->couponsTable());
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM {$quotedTable}");
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    public function countUsageByCustomer(int $couponId, ?int $customerId, ?string $customerEmail = null): int
    {
        return $this->usageLedger()->countUsageByCustomer($couponId, $customerId, $customerEmail);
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
        $this->usageLedger()->recordUsage($couponId, $customerId, $orderId, $discountApplied, $customerEmail);
    }

    /** @param array<string, mixed> $data */
    public function save(array $data): int
    {
        $couponsTable = $this->couponsTable();
        $p = $this->normalizeWritePayload($data);
        $isActive = (!array_key_exists('is_active', $data) || !empty($data['is_active'])) ? 1 : 0;

        try {
            $stmt = $this->pdo->prepare(
                "INSERT INTO `{$couponsTable}` (`code`, `name`, `discount_type`, `discount_value`, "
                . '`min_order_gross`, `max_discount_cap`, `usage_limit_total`, `usage_limit_per_user`, `used_count`, '
                . '`valid_from`, `valid_to`, `exclude_discounted`, `conditions_json`, `is_public`, `is_active`, '
                . '`created_at`, `updated_at`) VALUES (:code, :name, :type, :val, :min, :max, :limit, :per_user, 0, '
                . ':vfrom, :vto, :excl, :cond, :pub, :act, :created, :updated)'
            );
            $stmt->execute([
                ':code' => $p['code'], ':name' => $p['name'], ':type' => $p['type'], ':val' => $p['val'],
                ':min' => $p['min'], ':max' => $p['max'], ':limit' => $p['limit'], ':per_user' => $p['per_user'],
                ':vfrom' => $p['vfrom'], ':vto' => $p['vto'], ':excl' => $p['excl'], ':cond' => $p['cond'],
                ':pub' => $p['pub'], ':act' => $isActive, ':created' => $p['now'], ':updated' => $p['now'],
            ]);
        } catch (PDOException) {
            $stmt = $this->pdo->prepare(
                "INSERT INTO `{$couponsTable}` (`code`, `description`, `discount_type`, `discount_value`, "
                . '`min_order_amount`, `max_discount_amount`, `usage_limit`, `usage_count`, `valid_from`, `valid_to`, '
                . '`is_active`, `conditions_json`, `created_at`, `updated_at`) '
                . 'VALUES (:code, :desc, :type, :val, :min, :max, :limit, 0, :vfrom, :vto, :act, :cond, '
                . ':created, :updated)'
            );
            $stmt->execute([
                ':code' => $p['code'], ':desc' => $p['desc'], ':type' => $p['type'], ':val' => $p['val'],
                ':min' => $p['min'], ':max' => $p['max'], ':limit' => $p['limit'], ':vfrom' => $p['vfrom'],
                ':vto' => $p['vto'], ':act' => $isActive, ':cond' => $p['cond'],
                ':created' => $p['now'], ':updated' => $p['now'],
            ]);
        }

        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string, mixed> $data */
    public function update(int $id, array $data): bool
    {
        $couponsTable = $this->couponsTable();
        $p = $this->normalizeWritePayload($data);
        $isActive = !empty($data['is_active']) ? 1 : 0;

        try {
            $stmt = $this->pdo->prepare(
                "UPDATE `{$couponsTable}` SET `code` = :code, `name` = :name, `discount_type` = :type, "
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
                "UPDATE `{$couponsTable}` SET `code` = :code, `description` = :desc, `discount_type` = :type, "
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
        $stmt = $this->pdo->prepare('DELETE FROM `' . $this->couponsTable() . '` WHERE `id` = :id');
        return $stmt->execute([':id' => $id]);
    }

    public function incrementAutoApplyRedemption(string $upperCode, float $discountGross): void
    {
        $this->autoPromotionRepo()->incrementAutoApplyRedemption($upperCode, $discountGross);
    }

    /** @return ?array<string, mixed> */
    public function fetchActiveDefaultDiscountRow(): ?array
    {
        return $this->autoPromotionRepo()->fetchActiveDefaultDiscountRow();
    }

    /** @return list<array<string, mixed>> */
    public function fetchActiveAutoApplyCouponRows(string $nowStr): array
    {
        return $this->autoPromotionRepo()->fetchActiveAutoApplyCouponRows($nowStr);
    }

    private function selectCouponsSql(): string
    {
        return 'SELECT `id`, `code`, `name`, `discount_type`, `discount_value`, `min_order_gross`, '
            . '`max_discount_cap`, `usage_limit_total`, `usage_limit_per_user`, `used_count`, '
            . '`valid_from`, `valid_to`, `exclude_discounted`, `conditions_json`, `is_public`, `is_active`, '
            . '`created_at`, `updated_at` FROM `' . $this->couponsTable() . '` ';
    }

    private function selectCouponsLegacySql(): string
    {
        return 'SELECT `id`, `code`, `description`, `discount_type`, `discount_value`, `min_order_amount`, '
            . '`max_discount_amount`, `usage_limit`, `usage_count`, `valid_from`, `valid_to`, `is_active`, '
            . '`conditions_json`, `created_at`, `updated_at` FROM `' . $this->couponsTable() . '` ';
    }

    private function couponsTable(): string
    {
        return $this->tablePrefix . 'mod_coupons_records';
    }

    private function usageLedger(): SqlShopCouponUsageLedgerRepository
    {
        return new SqlShopCouponUsageLedgerRepository($this->pdo, $this->tablePrefix);
    }

    private function autoPromotionRepo(): SqlShopAutoPromotionRepository
    {
        return new SqlShopAutoPromotionRepository($this->pdo, $this->tablePrefix);
    }
}
