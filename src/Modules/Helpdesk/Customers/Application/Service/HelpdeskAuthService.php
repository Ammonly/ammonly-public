<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Helpdesk\Customers\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Helpdesk\Customers\Domain\Model\Customer;
use App\Modules\Helpdesk\Customers\Domain\Repository\CustomerRepositoryInterface;
use App\Modules\Helpdesk\Customers\Infrastructure\Repository\SqlCustomerRepository;

/**
 * Application service for Helpdesk Customer authentication and account lookup.
 */
final readonly class HelpdeskAuthService
{
    private const string TIMING_GUARD_BCRYPT_DIGEST = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';

    public function __construct(private CustomerRepositoryInterface $repository)
    {
    }

    /**
     * Authenticates a helpdesk customer by username (or email) and password.
     */
    public function authenticate(string $login, string $plainPassword): ?Customer
    {
        $customer = str_contains($login, '@')
            ? $this->repository->findByEmail($login)
            : $this->repository->findByUsername($login);

        if (
            $customer === null
            || !$customer->isActive()
            || $customer->isAiAgent()
            || strtolower($customer->getAuthMode()) === 'sso_only'
            || $this->isLockedOut($customer)
        ) {
            password_verify($plainPassword, self::TIMING_GUARD_BCRYPT_DIGEST);
            return null;
        }

        return $customer->verifyPassword($plainPassword) ? $customer : null;
    }

    private function isLockedOut(Customer $customer): bool
    {
        if (!$this->repository instanceof SqlCustomerRepository) {
            return false;
        }

        return $this->repository->isAccountLocked($customer->getId() ?? 0, $customer->getUsername());
    }

    public function findById(int $id): ?Customer
    {
        return $this->repository->findById($id);
    }
}

if (!class_exists('App\Modules\Tenant\Moderators\Application\Service\TenantAuthService', false)) {
    class_alias(
        HelpdeskAuthService::class,
        'App\Modules\Tenant\Moderators\Application\Service\TenantAuthService'
    );
}
