<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Client\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\ReleasedSessionValueReader;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Cryptography\ActorTokenSigner;
use App\Core\Tier\Domain\Model\AppTier;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Builds audience-bound Ed25519 `X-Actor-Token` headers for `HttpTierApiClient` and `InternalSubRequestApiClient`.
 *
 * @package App\Core\Api\Client\Support
 */
final readonly class TierClientActorTokenBuilder
{
    public static function build(
        ?ActorTokenSigner $actorSigner,
        AppTier $activeTier,
        AppTier $targetTier,
        ?PermissionContext $actorContext = null,
        ?CurrentUser $currentUser = null,
        ?SessionInterface $session = null,
    ): string {
        if ($actorSigner === null || !$actorSigner->canSign()) {
            return '';
        }

        $claims = self::resolveClaims($activeTier, $actorContext, $currentUser, $session);
        if ($claims === null) {
            return '';
        }

        return $actorSigner->createAudienceBoundToken(
            userId: $claims['user_id'],
            profileId: $claims['profile_id'],
            tierId: $activeTier->tierId(),
            audience: $targetTier->value,
            issuer: $activeTier->value,
            sessionId: $claims['session_id'],
            isSuperuser: $claims['is_superuser']
        );
    }

    /**
     * @return array{user_id: int, profile_id: int, session_id: string, is_superuser: bool}|null
     */
    private static function resolveClaims(
        AppTier $activeTier,
        ?PermissionContext $actorContext,
        ?CurrentUser $currentUser,
        ?SessionInterface $session,
    ): ?array {
        if ($actorContext !== null && $actorContext->isAuthenticated() && $actorContext->actorUserId > 0) {
            return [
                'user_id'      => $actorContext->actorUserId,
                'profile_id'   => max(0, (int) ($actorContext->actorProfileId ?? 0)),
                'session_id'   => (string) ($actorContext->requestId ?? ($session?->getId() ?? '')),
                'is_superuser' => $activeTier->isControlPlane() && $actorContext->isSuperuser,
            ];
        }

        $actorId = ($currentUser !== null && !$currentUser->isGuest())
            ? (int) ($currentUser->getId() ?? 0)
            : 0;
        if ($actorId <= 0) {
            return null;
        }

        $sessionUser = $session !== null ? ReleasedSessionValueReader::read($session, 'user') : null;

        return [
            'user_id'      => $actorId,
            'profile_id'   => is_array($sessionUser) ? max(0, (int) ($sessionUser['profile_id'] ?? 0)) : 0,
            'session_id'   => (string) ($session?->getId() ?? ''),
            'is_superuser' => is_array($sessionUser) && !empty($sessionUser['is_superuser']),
        ];
    }
}
