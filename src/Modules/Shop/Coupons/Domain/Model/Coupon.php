<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Coupons\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain entity representing an e-commerce promotional coupon and condition rules.
 *
 * @package App\Modules\Shop\Coupons\Domain\Model
 */
final readonly class Coupon
{
    public const string TYPE_PERCENTAGE = 'percentage';
    public const string TYPE_FIXED = 'fixed_amount';
    public const string TYPE_FREE_SHIPPING = 'free_shipping';
    public const string TYPE_BUY_X_GET_Y = 'buy_x_get_y';

    /**
     * @param int $id
     * @param string $code
     * @param string|null $description
     * @param string $discountType
     * @param float $discountValue
     * @param float $minOrderAmount
     * @param float|null $maxDiscountAmount
     * @param int|null $usageLimit
     * @param int $usageCount
     * @param string|null $validFrom
     * @param string|null $validTo
     * @param bool $isActive
     * @param array<string, mixed>|null $conditions
     * @param string $createdAt
     * @param string|null $updatedAt
     */
    public function __construct(
        public int $id,
        public string $code,
        public ?string $description,
        public string $discountType,
        public float $discountValue,
        public float $minOrderAmount = 0.0,
        public ?float $maxDiscountAmount = null,
        public ?int $usageLimit = null,
        public int $usageCount = 0,
        public ?string $validFrom = null,
        public ?string $validTo = null,
        public bool $isActive = true,
        public ?array $conditions = null,
        public string $createdAt = '',
        public ?string $updatedAt = null,
        public ?int $usageLimitPerUser = null,
        public bool $excludeDiscounted = false,
        public bool $isPublic = false
    ) {
    }

    /**
     * Hydrates a Coupon domain entity from a database record (supports 01_schema.sql and legacy aliases).
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $conditions = null;
        if (!empty($row['conditions_json']) && is_string($row['conditions_json'])) {
            $decoded = json_decode($row['conditions_json'], true);
            if (is_array($decoded)) {
                $conditions = $decoded;
            }
        }

        $desc = $row['name'] ?? $row['description'] ?? null;
        $minOrder = (float) ($row['min_order_gross'] ?? $row['min_order_amount'] ?? 0.0);
        $rawMax = $row['max_discount_cap'] ?? $row['max_discount_amount'] ?? null;
        $rawLimit = $row['usage_limit_total'] ?? $row['usage_limit'] ?? null;
        $usedCount = (int) ($row['used_count'] ?? $row['usage_count'] ?? 0);
        $perUserLimit = isset($row['usage_limit_per_user']) ? (int) $row['usage_limit_per_user'] : null;
        $isPublic = isset($row['is_public'])
            ? !empty($row['is_public'])
            : !empty($conditions['is_public']);

        return new self(
            id: (int) $row['id'],
            code: (string) $row['code'],
            description: $desc !== null ? (string) $desc : null,
            discountType: (string) $row['discount_type'],
            discountValue: (float) $row['discount_value'],
            minOrderAmount: $minOrder,
            maxDiscountAmount: $rawMax !== null ? (float) $rawMax : null,
            usageLimit: $rawLimit !== null ? (int) $rawLimit : null,
            usageCount: $usedCount,
            validFrom: ($row['valid_from'] ?? null) !== null ? (string) $row['valid_from'] : null,
            validTo: ($row['valid_to'] ?? null) !== null ? (string) $row['valid_to'] : null,
            isActive: (bool) ($row['is_active'] ?? false),
            conditions: $conditions,
            createdAt: (string) ($row['created_at'] ?? ''),
            updatedAt: ($row['updated_at'] ?? null) !== null ? (string) $row['updated_at'] : null,
            usageLimitPerUser: $perUserLimit,
            excludeDiscounted: !empty($row['exclude_discounted']),
            isPublic: $isPublic
        );
    }

    /**
     * Checks whether the coupon is currently within its operational time validity window.
     *
     * @param string|null $referenceTime ISO datetime or null for current time.
     * @return bool
     */
    public function isWithinTimeWindow(?string $referenceTime = null): bool
    {
        $now = $referenceTime ?? (new \DateTimeImmutable())->format('Y-m-d H:i:s');

        if ($this->validFrom !== null && $now < $this->validFrom) {
            return false;
        }

        if ($this->validTo !== null && $now > $this->validTo) {
            return false;
        }

        return true;
    }

    /**
     * Verifies if total coupon usage limit has not been exhausted.
     *
     * @return bool
     */
    public function hasRemainingUsage(): bool
    {
        if ($this->usageLimit === null) {
            return true;
        }

        return $this->usageCount < $this->usageLimit;
    }
}
