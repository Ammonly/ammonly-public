<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Customer\Domain\Model\ShopCustomer;

/**
 * Domain repository contract for managing storefront customer accounts and orders.
 *
 * @package App\Modules\Shop\Customer\Domain\Repository
 */
interface ShopCustomerRepositoryInterface
{
    public function findByEmail(string $email): ?ShopCustomer;

    public function findById(int $id): ?ShopCustomer;

    public function create(ShopCustomer $customer): ShopCustomer;

    public function update(ShopCustomer $customer): bool;

    public function updateLastLogin(int $id): void;

    /**
     * Records that the customer has proven control of the account e-mail address.
     *
     * @return bool TRUE when a pending confirmation existed.
     */
    public function markEmailVerified(int $customerId): bool;

    public function revokeOtherSessions(int $customerId, ?string $keepSessionToken = null): void;

    /**
     * @return list<array<string, mixed>>
     */
    public function getCustomerOrders(int $customerId, int $limit = 50, int $offset = 0): array;

    public function countCustomerOrders(int $customerId): int;

    /**
     * @return array<string, mixed>|null
     */
    public function getCustomerOrderById(int $customerId, int $orderId): ?array;

    /**
     * @return array<string, mixed>|null
     */
    public function getOrderById(int $orderId): ?array;
}
