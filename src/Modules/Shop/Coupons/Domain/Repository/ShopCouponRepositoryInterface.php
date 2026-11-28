<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Coupons\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Coupons\Domain\Model\Coupon;

/**
 * Repository interface managing coupon entities and redemption tracking.
 *
 * @package App\Modules\Shop\Coupons\Domain\Repository
 */
interface ShopCouponRepositoryInterface
{
    public function findByCode(string $code): ?Coupon;

    public function findById(int $id): ?Coupon;

    /**
     * @param int $limit
     * @param int $offset
     * @return list<Coupon>
     */
    public function findAll(int $limit = 50, int $offset = 0): array;

    public function countAll(): int;

    public function countUsageByCustomer(int $couponId, ?int $customerId, ?string $customerEmail = null): int;

    public function recordUsage(
        int $couponId,
        ?int $customerId,
        ?int $orderId,
        float $discountApplied,
        ?string $customerEmail = null
    ): void;

    /**
     * @param array<string, mixed> $data
     * @return int Created coupon ID.
     */
    public function save(array $data): int;

    /**
     * @param int $id
     * @param array<string, mixed> $data
     * @return bool
     */
    public function update(int $id, array $data): bool;

    public function delete(int $id): bool;
}
