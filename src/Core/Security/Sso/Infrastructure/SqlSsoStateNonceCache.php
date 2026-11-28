<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Infrastructure;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\NonceCacheInterface;
use App\Core\Security\Sso\Domain\Repository\SsoAuthStateRepositoryInterface;

/**
 * Persistent SQL-backed NonceCacheInterface adapter delegating OIDC Back-Channel Logout `jti`
 * and SAML Single Logout `ID` replay prevention to `SsoAuthStateRepositoryInterface`.
 */
final readonly class SqlSsoStateNonceCache implements NonceCacheInterface
{
    public const string STATE_TYPE_REPLAY_NONCE = 'sso_replay_nonce';

    public function __construct(
        private SsoAuthStateRepositoryInterface $stateRepository,
        private int $tierId = 1
    ) {
    }

    /** {@inheritdoc} */
    public function recordNonce(string $nonce, int $ttlSeconds): bool
    {
        $clean = trim($nonce);
        if ($clean === '') {
            return false;
        }

        return $this->stateRepository->recordConsumedToken(
            rawToken: $clean,
            stateType: self::STATE_TYPE_REPLAY_NONCE,
            tierId: max(1, $this->tierId),
            ttlSeconds: max(30, $ttlSeconds)
        );
    }

    /** {@inheritdoc} */
    public function prune(): void
    {
        $this->stateRepository->purgeExpired();
    }
}
