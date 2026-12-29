<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Customer\Domain\Repository\CmsCustomerEmailVerificationRepositoryInterface;
use DateTimeImmutable;

/**
 * Issues and redeems the e-mail ownership confirmation of self-registered storefront accounts.
 *
 * Registration alone proves nothing about the mailbox, so e-mail based ownership scopes (orders shared with the
 * address, mirrored tickets) stay closed until the confirmation link is redeemed. Redeeming requires the session of
 * the very account the link was issued for: a mailbox owner who merely opens a link sent because somebody else
 * registered their address can never activate that stranger's account (account pre-hijacking).
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Application\Service
 */
final readonly class CmsCustomerEmailVerificationService
{
    public const int TOKEN_TTL_HOURS = 48;
    public const int RESEND_COOLDOWN_SECONDS = 120;

    public function __construct(private CmsCustomerEmailVerificationRepositoryInterface $repository)
    {
    }

    public function isPending(int $customerId): bool
    {
        return $customerId > 0 && $this->repository->isPending($customerId);
    }

    /**
     * Issues a fresh confirmation token; the previous one stops working.
     *
     * @return ?string Raw token for the e-mailed link, NULL when nothing is pending or the resend cooldown applies.
     */
    public function issueToken(int $customerId, ?DateTimeImmutable $now = null): ?string
    {
        $now ??= new DateTimeImmutable();
        if (!$this->isPending($customerId) || $this->isCoolingDown($customerId, $now)) {
            return null;
        }
        $rawToken = bin2hex(random_bytes(32));
        $this->repository->storeToken(
            $customerId,
            hash('sha256', $rawToken),
            $now->modify('+' . self::TOKEN_TTL_HOURS . ' hours'),
            $now
        );

        return $rawToken;
    }

    /**
     * @return bool TRUE when the token is valid for the given authenticated customer (nothing is changed).
     */
    public function isRedeemableBy(int $sessionCustomerId, string $rawToken, ?DateTimeImmutable $now = null): bool
    {
        $rawToken = trim($rawToken);
        if ($sessionCustomerId <= 0 || preg_match('/^[a-f0-9]{64}$/', $rawToken) !== 1) {
            return false;
        }
        $ownerId = $this->repository->findCustomerIdByTokenHash(
            hash('sha256', $rawToken),
            $now ?? new DateTimeImmutable()
        );

        return $ownerId !== null && $ownerId === $sessionCustomerId;
    }

    /**
     * Confirms e-mail ownership for the authenticated customer the token was issued for.
     */
    public function confirm(int $sessionCustomerId, string $rawToken, ?DateTimeImmutable $now = null): bool
    {
        return $this->isRedeemableBy($sessionCustomerId, $rawToken, $now)
            && $this->repository->clear($sessionCustomerId);
    }

    private function isCoolingDown(int $customerId, DateTimeImmutable $now): bool
    {
        $lastSentAt = $this->repository->findLastSentAt($customerId);

        return $lastSentAt !== null
            && $now->getTimestamp() - $lastSentAt->getTimestamp() < self::RESEND_COOLDOWN_SECONDS;
    }
}
