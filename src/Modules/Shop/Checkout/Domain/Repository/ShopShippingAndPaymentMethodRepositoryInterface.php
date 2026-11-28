<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Checkout\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain Repository Contract for Storefront Shipping & Payment Methods (`s_mod_*_methods_records`).
 *
 * @package App\Modules\Shop\Checkout\Domain\Repository
 */
interface ShopShippingAndPaymentMethodRepositoryInterface
{
    /**
     * @return list<array<string, mixed>>
     */
    public function findActiveShippingMethods(bool $physicalOnly = false): array;

    /**
     * @return list<array<string, mixed>>
     */
    public function findActivePaymentMethods(?string $orderType = null, ?float $orderGross = null): array;
}
