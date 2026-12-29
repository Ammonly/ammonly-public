<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain repository contract for Post-Purchase Grace Window order tracking and self-service mutations.
 */
interface CmsCheckoutLogisticsRepositoryInterface
{
    /**
     * @return ?array<string, mixed>
     */
    public function findTrackedOrderByNumber(string $cleanOrderNumber): ?array;

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchTrackedOrderItems(int $orderId): array;

    /**
     * @return ?array<string, mixed>
     */
    public function lockOrderForGraceUpdate(int $orderId): ?array;

    public function updateOrderAddresses(int $orderId, string $shippingJson, string $billingJson): void;

    /**
     * @param array<string, mixed> $itemParams
     * @param array{net: float, tax: float, gross: float, credit_gross?: float} $deltas
     */
    public function appendOrderItemAndAdjustTotals(
        int $orderId,
        array $itemParams,
        array $deltas,
        bool $requiresSurcharge = false,
        float $priorPaidGross = 0.0,
        ?int $b2bCreditCompanyId = null,
    ): void;
}
