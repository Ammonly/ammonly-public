<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Security\AccountLockouts\Domain\Model\AccountLockout;

/**
 * Domain Repository Contract for AccountLockout entities.
 *
 * Decoupled from infrastructure persistence details.
 */
interface AccountLockoutRepositoryInterface
{
    /**
     * Finds an account lockout record by its primary key ID.
     */
    public function findById(int $id): ?AccountLockout;

    /**
     * Finds the currently active lockout for a given subject type and ID, if any exists.
     */
    public function findActiveLockout(string $subjectType, int $subjectId): ?AccountLockout;

    /**
     * Finds the currently active lockout for a given login identifier (username or email).
     */
    public function findActiveLockoutByIdentifier(string $loginIdentifier): ?AccountLockout;

    /**
     * Persists an account lockout entity to storage and returns its primary key ID.
     */
    public function save(AccountLockout $lockout): int;

    /**
     * Counts recent failed authentication attempts for a login identifier within a time window.
     *
     * With `$userId` the failures of that account under any other login spelling are counted too. Refusals of an
     * already locked account or blocked IP are never counted.
     */
    public function countFailedAttemptsInWindow(string $loginIdentifier, int $windowSeconds, ?int $userId = null): int;

    /**
     * Counts recent failed authentication attempts originating from a specific IP address within a time window.
     */
    public function countFailedAttemptsFromIpInWindow(string $ipAddress, int $windowSeconds): int;

    /**
     * Retrieves unique source IP addresses for failed attempts on an identifier within a window.
     *
     * @return list<string>
     */
    public function getRecentFailedIps(string $loginIdentifier, int $windowSeconds, ?int $userId = null): array;

    /**
     * Finds a paginated list of account lockouts matching optional filter and search criteria.
     *
     * @return list<AccountLockout>
     */
    public function findAll(
        int $limit = 20,
        int $offset = 0,
        ?string $statusFilter = null,
        ?string $search = null
    ): array;

    /**
     * Counts total account lockouts matching optional filter and search criteria.
     */
    public function countAll(?string $statusFilter = null, ?string $search = null): int;
}
