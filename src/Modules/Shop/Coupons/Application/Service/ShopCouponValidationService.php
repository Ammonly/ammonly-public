<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Coupons\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Coupons\Domain\Model\Coupon;
use App\Modules\Shop\Coupons\Domain\Repository\ShopCouponRepositoryInterface;
use InvalidArgumentException;

/**
 * Service validating coupon existence, eligibility rules, and customer usage limits.
 *
 * @package App\Modules\Shop\Coupons\Application\Service
 */
final readonly class ShopCouponValidationService
{
    public function __construct(
        private ShopCouponRepositoryInterface $couponRepo
    ) {
    }

    /**
     * Validates whether a coupon code is eligible for redemption against order total and customer/guest identity.
     *
     * @param string $code Promotional code entered by customer.
     * @param float $cartGrossTotal Total cart value before discounts.
     * @param int|null $customerId Optional customer ID for per-customer quota validation.
     * @param string|null $customerEmail Optional guest/customer email for per-user quota validation.
     * @return Coupon Validated coupon domain model.
     * @throws InvalidArgumentException When validation fails with descriptive message.
     */
    public function validateCoupon(
        string $code,
        float $cartGrossTotal,
        ?int $customerId = null,
        ?string $customerEmail = null,
        string $currencyCode = ''
    ): Coupon {
        $cleanCode = strtoupper(trim($code));
        if ($cleanCode === '') {
            throw new InvalidArgumentException('Please provide a discount code.');
        }

        $coupon = $this->couponRepo->findByCode($cleanCode);
        if ($coupon === null || !$coupon->isActive) {
            throw new InvalidArgumentException('The provided discount code is invalid or inactive.');
        }

        if (!$coupon->isWithinTimeWindow()) {
            throw new InvalidArgumentException('The provided discount code has expired or is not yet active.');
        }

        if (!$coupon->hasRemainingUsage()) {
            throw new InvalidArgumentException('The usage limit for this discount code has been reached.');
        }

        if ($cartGrossTotal < $coupon->minOrderAmount) {
            $formattedMin = number_format($coupon->minOrderAmount, 2, ',', ' ');
            $curSuffix = trim($currencyCode) !== '' ? ' ' . strtoupper(trim($currencyCode)) : '';
            throw new InvalidArgumentException(
                sprintf('Minimum order amount required for this code is %s%s.', $formattedMin, $curSuffix)
            );
        }

        $limitPerCustomer = isset($coupon->conditions['limit_per_customer'])
            ? (int) $coupon->conditions['limit_per_customer']
            : $coupon->usageLimitPerUser;
        if ($limitPerCustomer !== null && $limitPerCustomer > 0) {
            $this->enforcePerUserLimit($coupon->id, $limitPerCustomer, $customerId, $customerEmail);
        }

        return $coupon;
    }

    private function enforcePerUserLimit(
        int $couponId,
        int $limitPerCustomer,
        ?int $customerId,
        ?string $customerEmail
    ): void {
        $cleanEmail = $customerEmail !== null ? strtolower(trim($customerEmail)) : '';
        $hasUserId = $customerId !== null && $customerId > 0;

        if (!$hasUserId && $cleanEmail === '') {
            throw new InvalidArgumentException(
                'Please sign in or enter your email address to apply this discount code.'
            );
        }

        $usageCount = $this->couponRepo->countUsageByCustomer(
            $couponId,
            $hasUserId ? $customerId : null,
            $cleanEmail !== '' ? $cleanEmail : null
        );
        if ($usageCount >= $limitPerCustomer) {
            throw new InvalidArgumentException(
                'You have already reached the maximum allowed uses for this discount code.'
            );
        }
    }
}
