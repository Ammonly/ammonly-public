<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Helpdesk\Customers\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Helpdesk\Customers\Domain\Model\Customer;

/**
 * Domain Repository Interface for Helpdesk Customers.
 */
interface CustomerRepositoryInterface
{
    public function findById(int $id): ?Customer;

    public function findByUsername(string $username): ?Customer;

    public function findByEmail(string $email): ?Customer;

    public function save(Customer $customer): void;
}

if (!interface_exists('App\Modules\Tenant\Moderators\Domain\Repository\ModeratorRepositoryInterface', false)) {
    class_alias(
        CustomerRepositoryInterface::class,
        'App\Modules\Tenant\Moderators\Domain\Repository\ModeratorRepositoryInterface'
    );
}
