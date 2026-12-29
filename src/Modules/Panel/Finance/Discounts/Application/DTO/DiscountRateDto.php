<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Discounts\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for creating or updating a DiscountRate with Yii3 validation rules.
 */
final readonly class DiscountRateDto
{
    /**
     * DiscountRateDto constructor.
     */
    public function __construct(
        public ?int $id = null,
        #[Required(message: 'Discount code cannot be empty.')]
        #[Length(min: 1, max: 32)]
        public string $discountCode = '',
        #[Required(message: 'Discount name cannot be empty.')]
        #[Length(min: 1, max: 128)]
        public string $discountName = '',
        #[In(['percent', 'amount'])]
        public string $discountType = 'percent',
        #[Required(message: 'Discount value cannot be empty.')]
        #[Number(min: 0, lessThanMinMessage: 'Discount value cannot be negative.')]
        public float $discountValue = 0.0,
        public bool $isDefault = false,
        public bool $isActive = true,
    ) {
        if ($this->discountCode === '') {
            throw new InvalidArgumentException('Discount code cannot be empty.');
        }
        if ($this->discountName === '') {
            throw new InvalidArgumentException('Discount name cannot be empty.');
        }
        if (!in_array($this->discountType, ['percent', 'amount'], true)) {
            throw new InvalidArgumentException('Invalid discount type.');
        }
        if ($this->discountValue < 0.0) {
            throw new InvalidArgumentException('Discount value cannot be negative.');
        }
        if ($this->discountType === 'percent' && $this->discountValue > 100.0) {
            throw new InvalidArgumentException('Percentage discount cannot exceed 100%.');
        }
    }

    /**
     * Create DTO from raw array (e.g. from JSON body or POST form data).
     *
     * @param array<string, mixed> $data Input associative array.
     * @param int|null $id Optional record ID.
     * @return self Hydrated DTO instance.
     */
    public static function fromArray(array $data, ?int $id = null): self
    {
        $code = trim((string) ($data['discount_code'] ?? ($data['discountCode'] ?? '')));
        $name = trim((string) ($data['discount_name'] ?? ($data['discountName'] ?? '')));
        $type = trim((string) ($data['discount_type'] ?? ($data['discountType'] ?? 'percent')));
        $val = (float) ($data['discount_value'] ?? ($data['discountValue'] ?? 0.0));
        $rawId = $id ?? ($data['id'] ?? null);
        $resolvedId = ($rawId !== null && $rawId !== '' && (int) $rawId > 0) ? (int) $rawId : null;

        return new self(
            id: $resolvedId,
            discountCode: $code,
            discountName: $name,
            discountType: $type,
            discountValue: $val,
            isDefault: !empty($data['is_default']),
            isActive: isset($data['is_active']) ? (bool) $data['is_active'] : true,
        );
    }

    /**
     * Converts DTO to array mapping.
     *
     * @return array<string, mixed> Key-value dictionary.
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'discount_code' => $this->discountCode,
            'discount_name' => $this->discountName,
            'discount_type' => $this->discountType,
            'discount_value' => $this->discountValue,
            'is_default' => $this->isDefault,
            'is_active' => $this->isActive,
        ];
    }
}
