<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Security\AccountLockouts\Domain\Model\AccountUnlockToken;
use DateTimeImmutable;

/**
 * Domain Repository Contract for AccountUnlockToken entities.
 */
interface AccountUnlockTokenRepositoryInterface
{
    /**
     * Persists an account unlock token entity to storage and returns its primary key ID.
     */
    public function save(AccountUnlockToken $token): int;

    /**
     * Finds a valid, unconsumed token entity by its SHA-256 token hash.
     */
    public function findByTokenHash(string $tokenHash): ?AccountUnlockToken;

    /**
     * Atomically consumes a valid, unexpired, unconsumed token by hash (TOCTOU-safe).
     */
    public function consumeTokenByHash(string $tokenHash, DateTimeImmutable $now): ?AccountUnlockToken;

    /**
     * Invalidates all existing unlock tokens for a given lockout record.
     */
    public function invalidateTokensForLockout(int $lockoutId): void;
}
