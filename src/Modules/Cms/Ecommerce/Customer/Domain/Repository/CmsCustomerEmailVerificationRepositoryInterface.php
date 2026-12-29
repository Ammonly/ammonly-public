<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;

/**
 * Persistence contract for pending storefront e-mail ownership confirmations.
 *
 * A pending entry means the account was self-registered and nobody has proven control of its mailbox yet.
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Domain\Repository
 */
interface CmsCustomerEmailVerificationRepositoryInterface
{
    public function isPending(int $customerId): bool;

    public function markPending(int $customerId, string $email): void;

    /**
     * Stores the hash of a freshly issued confirmation token, replacing any earlier one.
     */
    public function storeToken(
        int $customerId,
        string $tokenHash,
        DateTimeImmutable $expiresAt,
        DateTimeImmutable $sentAt
    ): void;

    /**
     * @return ?int Customer id the unexpired token was issued for, NULL when unknown or expired.
     */
    public function findCustomerIdByTokenHash(string $tokenHash, DateTimeImmutable $now): ?int;

    public function findLastSentAt(int $customerId): ?DateTimeImmutable;

    /**
     * @return bool TRUE when a pending entry existed and was removed.
     */
    public function clear(int $customerId): bool;
}
