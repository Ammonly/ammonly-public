<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Discounts\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Finance\Discounts\Domain\ValueObject\DiscountType;
use App\Shared\Domain\Model\AuditableEntityTrait;

/**
 * Domain Aggregate Root representing a discount rate configuration.
 */
final class DiscountRate
{
    use AuditableEntityTrait;

    /**
     * DiscountRate constructor.
     *
     * @param int|null $id Database primary key ID
     * @param string $discountCode Unique identifying code (e.g. RABAT_5)
     * @param string $discountName Descriptive name of the discount
     * @param DiscountType $discountType Calculation mode (percentage or fixed amount)
     * @param float $discountValue Numerical value of discount
     * @param bool $isDefault Flag indicating if this is default discount
     * @param bool $isActive Flag indicating if discount is currently active
     * @param int $owner User ID of the owner
     * @param string|null $createdAt Timestamp of creation
     * @param string|null $updatedAt Timestamp of last update
     */
    public function __construct(
        ?int $id,
        public string $discountCode,
        public string $discountName,
        public DiscountType $discountType,
        public float $discountValue,
        bool $isDefault = false,
        bool $isActive = true,
        int $owner = 1,
        ?string $createdAt = null,
        ?string $updatedAt = null,
    ) {
        $this->id = $id;
        $this->isDefault = $isDefault;
        $this->isActive = $isActive;
        $this->owner = $owner;
        $this->createdAt = $createdAt;
        $this->updatedAt = $updatedAt;
    }

    /**
     * Convert DiscountRate aggregate to associative array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'discount_code' => $this->discountCode,
            'discount_name' => $this->discountName,
            'discount_type' => $this->discountType->value,
            'discount_value' => $this->discountValue,
            'is_default' => $this->isDefault,
            'is_active' => $this->isActive,
            'owner' => $this->owner,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
