<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Checkout\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;

/**
 * Order aggregate root representing a completed customer purchase.
 *
 * Supports both individual customers (B2C) and registered business entities (B2B).
 *
 * @package App\Modules\Shop\Checkout\Domain\Model
 */
final class Order
{
    /**
     * @param int                  $id
     * @param string               $orderNumber
     * @param ?int                 $userId
     * @param string               $orderType ('b2c' | 'b2b')
     * @param string               $status
     * @param ?int                 $companyId
     * @param int                  $contactId
     * @param array<string, mixed> $billingAddress
     * @param array<string, mixed> $shippingAddress
     * @param string               $shippingMethod
     * @param float                $shippingCostGross
     * @param string               $paymentMethod
     * @param string               $paymentStatus
     * @param float                $totalNet
     * @param float                $totalTax
     * @param float                $totalGross
     * @param string               $currency
     * @param ?int                 $crmOrderId
     * @param ?string              $customerNote
     * @param ?DateTimeImmutable   $createdAt
     * @param list<OrderItem>      $items
     */
    public function __construct(
        public int $id,
        public string $orderNumber,
        public ?int $userId,
        public string $orderType,
        public string $status,
        public ?int $companyId,
        public int $contactId,
        public array $billingAddress,
        public array $shippingAddress,
        public string $shippingMethod,
        public float $shippingCostGross,
        public string $paymentMethod,
        public string $paymentStatus,
        public float $totalNet,
        public float $totalTax,
        public float $totalGross,
        public string $currency = 'EUR',
        public ?int $crmOrderId = null,
        public ?string $customerNote = null,
        public ?DateTimeImmutable $createdAt = null,
        public array $items = [],
        public float $exchangeRate = 1.0,
        public ?string $currencyTableNo = null,
        public ?string $currencyRateDate = null
    ) {
        $this->createdAt ??= new DateTimeImmutable();
    }

    /**
     * Checks if order was placed by a registered company (B2B).
     */
    public function isB2b(): bool
    {
        return $this->orderType === 'b2b' && $this->companyId !== null;
    }
}
