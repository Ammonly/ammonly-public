<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Coupons\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * DTO carrying results of coupon evaluation against current cart contents.
 *
 * @package App\Modules\Shop\Coupons\Application\DTO
 */
final readonly class ShopCouponCalculationDto
{
    public function __construct(
        public bool $isValid,
        public ?string $code,
        public string $discountType,
        public float $discountAmountGross,
        public bool $isFreeShipping,
        public ?string $errorMessage = null,
        public ?string $successMessage = null,
        public ?int $couponId = null
    ) {
    }

    public static function invalid(string $message): self
    {
        return new self(
            isValid: false,
            code: null,
            discountType: '',
            discountAmountGross: 0.0,
            isFreeShipping: false,
            errorMessage: $message,
            successMessage: null,
            couponId: null
        );
    }

    public static function valid(
        string $code,
        string $discountType,
        float $discountAmountGross,
        bool $isFreeShipping,
        ?string $successMessage = null,
        ?int $couponId = null
    ): self {
        return new self(
            isValid: true,
            code: $code,
            discountType: $discountType,
            discountAmountGross: round(max(0.0, $discountAmountGross), 2),
            isFreeShipping: $isFreeShipping,
            errorMessage: null,
            successMessage: $successMessage,
            couponId: $couponId
        );
    }
}
