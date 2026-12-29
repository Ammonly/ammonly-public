<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Customer\Domain\Model\CmsCustomer;

/**
 * Domain repository contract for managing storefront customer accounts and orders.
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Domain\Repository
 */
interface CmsCustomerRepositoryInterface
{
    public function findByEmail(string $email): ?CmsCustomer;

    public function findById(int $id): ?CmsCustomer;

    public function create(CmsCustomer $customer): CmsCustomer;

    public function update(CmsCustomer $customer): bool;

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
