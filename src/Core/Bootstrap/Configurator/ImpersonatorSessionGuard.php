<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use Closure;
use Yiisoft\Session\SessionInterface;

/**
 * Re-validates the impersonator behind an impersonation session on every request.
 *
 * An impersonation session acts with the impersonator's authority, so it must end as soon as that account is
 * deactivated, removed or has its password changed, exactly like the impersonator's own session would.
 *
 * @package App\Core\Bootstrap\Configurator
 */
final readonly class ImpersonatorSessionGuard
{
    public const string SESSION_SNAPSHOT_KEY = 'impersonator_user';

    /**
     * @param AppTier                                  $sessionTier       Tier the session is bound to.
     * @param Closure(AppTier): UserRepositoryInterface $repositoryForTier User repository of the impersonator tier.
     * @return bool TRUE for an ordinary session or an impersonation whose impersonator is still entitled to it.
     */
    public function isSessionTrusted(SessionInterface $session, AppTier $sessionTier, Closure $repositoryForTier): bool
    {
        if (!$session->has(self::SESSION_SNAPSHOT_KEY)) {
            return true;
        }
        $snapshot = $session->get(self::SESSION_SNAPSHOT_KEY);
        $tierId = is_array($snapshot) ? (int) ($snapshot['auth_tier_id'] ?? 0) : 0;

        return $this->isStillTrusted($snapshot, $repositoryForTier(AppTier::tryFromTierId($tierId) ?? $sessionTier));
    }

    /**
     * @param mixed $snapshot The `impersonator_user` session snapshot taken when the impersonation started.
     */
    public function isStillTrusted(mixed $snapshot, UserRepositoryInterface $impersonatorRepository): bool
    {
        $impersonatorId = is_array($snapshot) ? (int) ($snapshot['id'] ?? 0) : 0;
        $impersonator = $impersonatorId > 0 ? $impersonatorRepository->findById($impersonatorId) : null;
        if ($impersonator === null || !$impersonator->isActive()) {
            return false;
        }
        $passwordHash = $impersonator->getPasswordHash();
        $fingerprint = is_array($snapshot) ? ($snapshot['password_fingerprint'] ?? null) : null;

        return $passwordHash === '' || (
            is_string($fingerprint) && $fingerprint !== '' && hash_equals(hash('sha256', $passwordHash), $fingerprint)
        );
    }
}
