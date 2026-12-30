<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Identity;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\ActiveTierContext;
use App\Core\Tier\Domain\Model\AppTier;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Unified multi-tier session identity resolver bridging standard Core operator sessions (`user_id` / `user`)
 * and external/portal sessions (`portal_actor_id` / `cms_customer_id`) across any tier (`t1_..tN_`).
 */
final readonly class TierPortalSessionManager
{
    public const string KEY_PORTAL_ACTOR_ID = 'portal_actor_id';
    public const string KEY_PORTAL_ACTOR_DATA = 'portal_actor';
    public const string KEY_LEGACY_CUSTOMER_ID = 'cms_customer_id';
    public const string KEY_LEGACY_CUSTOMER_DATA = 'cms_customer';
    public const string KEY_USER_ID = 'user_id';
    public const string KEY_USER_DATA = 'user';
    public const string KEY_AUTH_TIER_ID = 'auth_tier_id';

    public static function resolveActorId(
        ?ServerRequestInterface $request,
        ?SessionInterface $session,
        ?AppTier $tier = null,
    ): ?int {
        $targetTier = $tier ?? ActiveTierContext::tier(null, null);
        $attrId = self::resolveRequestAttributeActorId($request);
        if ($attrId !== null) {
            return $attrId;
        }
        if ($session === null || !self::matchesSessionTier($session, $targetTier)) {
            return null;
        }

        $candidate = self::extractPositiveSessionScalarId($session);

        return $candidate ?? ($session->has(self::KEY_USER_DATA)
            || $session->has(self::KEY_PORTAL_ACTOR_DATA)
            || $session->has(self::KEY_LEGACY_CUSTOMER_DATA)
                ? self::extractIdFromSessionPayload($session)
                : null);
    }

    public static function isAuthenticatedOnTier(
        ServerRequestInterface $request,
        ?SessionInterface $session,
        AppTier $tier,
    ): bool {
        return self::resolveActorId($request, $session, $tier) !== null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function resolveActorSessionData(
        ?ServerRequestInterface $request,
        ?SessionInterface $session,
        ?AppTier $tier = null,
        bool $normalize = true,
    ): ?array {
        $targetTier = $tier ?? ActiveTierContext::tier(null, null);
        $actorId = self::resolveActorId($request, $session, $targetTier);
        if ($actorId === null) {
            return null;
        }
        if ($session === null) {
            return $normalize ? ['id' => $actorId, 'tier_id' => $targetTier->tierId()] : ['id' => $actorId];
        }

        return self::extractNormalizedPayloadFromSession($session, $actorId, $targetTier, $normalize);
    }

    private static function extractPositiveSessionScalarId(SessionInterface $session): ?int
    {
        foreach ([self::KEY_USER_ID, self::KEY_PORTAL_ACTOR_ID] as $key) {
            if ($session->has($key)) {
                $val = $session->get($key);
                if ($val !== null && is_numeric($val) && (int) $val > 0) {
                    return (int) $val;
                }
            }
        }
        $legacy = $session->get(self::KEY_LEGACY_CUSTOMER_ID);

        return ($legacy !== null && is_numeric($legacy) && (int) $legacy > 0) ? (int) $legacy : null;
    }

    /** @return array<string, mixed> */
    private static function extractNormalizedPayloadFromSession(
        SessionInterface $session,
        int $actorId,
        AppTier $targetTier,
        bool $normalize = true,
    ): array {
        foreach ([self::KEY_PORTAL_ACTOR_DATA, self::KEY_LEGACY_CUSTOMER_DATA, self::KEY_USER_DATA] as $dataKey) {
            $payload = $session->get($dataKey);
            if (is_array($payload)) {
                return $normalize
                    ? self::normalizeActorArray($payload, $actorId, $targetTier, $dataKey === self::KEY_USER_DATA)
                    : ($payload + ['id' => $actorId]);
            }
        }
        $fallback = [
            'id'        => $actorId,
            'email'     => (string) ($session->get('shop_customer_email') ?? $session->get('cms_customer_email') ?? ''),
            'full_name' => (string) ($session->get('shop_customer_name') ?? $session->get('cms_customer_name') ?? ''),
        ];

        return $normalize ? ($fallback + ['tier_id' => $targetTier->tierId()]) : $fallback;
    }

    private static function resolveRequestAttributeActorId(?ServerRequestInterface $request): ?int
    {
        if ($request === null) {
            return null;
        }
        foreach ([self::KEY_PORTAL_ACTOR_ID, self::KEY_LEGACY_CUSTOMER_ID, self::KEY_USER_ID] as $attr) {
            $raw = $request->getAttribute($attr);
            if ($raw !== null && is_numeric($raw) && (int) $raw > 0) {
                return (int) $raw;
            }
        }
        $reqUser = $request->getAttribute(self::KEY_USER_DATA);

        return (is_array($reqUser) && is_numeric($reqUser['id'] ?? null) && (int) $reqUser['id'] > 0)
            ? (int) $reqUser['id']
            : null;
    }

    private static function matchesSessionTier(SessionInterface $session, AppTier $targetTier): bool
    {
        if (!$session->has(self::KEY_AUTH_TIER_ID)) {
            return true;
        }
        $rawTierId = $session->get(self::KEY_AUTH_TIER_ID);
        if ($rawTierId === null) {
            return true;
        }
        $sessionTierId = (int) $rawTierId;

        return $sessionTierId <= 0 || $sessionTierId === $targetTier->tierId();
    }

    private static function extractIdFromSessionPayload(SessionInterface $session): ?int
    {
        foreach ([self::KEY_USER_DATA, self::KEY_PORTAL_ACTOR_DATA, self::KEY_LEGACY_CUSTOMER_DATA] as $key) {
            $data = $session->get($key);
            if (is_array($data) && is_numeric($data['id'] ?? null) && (int) $data['id'] > 0) {
                return (int) $data['id'];
            }
            if (is_object($data) && isset($data->id) && is_numeric($data->id) && (int) $data->id > 0) {
                return (int) $data->id;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function normalizeActorArray(
        array $payload,
        int $actorId,
        AppTier $tier,
        bool $isOperatorUser,
    ): array {
        $fullName = trim((string) ($payload['full_name'] ?? (
            trim((string) ($payload['first_name'] ?? '')) . ' ' . trim((string) ($payload['last_name'] ?? ''))
        )));
        $username = trim((string) ($payload['username'] ?? ($fullName !== '' ? $fullName : ($payload['email'] ?? ''))));

        return $payload + [
            'id'             => $actorId,
            'username'       => $username,
            'full_name'      => $fullName !== '' ? $fullName : $username,
            'email'          => strtolower(trim((string) ($payload['email'] ?? ''))),
            'email_verified' => $isOperatorUser ? true : (bool) ($payload['email_verified'] ?? false),
            'is_superuser'   => $isOperatorUser ? (bool) ($payload['is_superuser'] ?? false) : false,
            'profile_id'     => is_numeric($payload['profile_id'] ?? null) ? (int) $payload['profile_id'] : 0,
            'access_id'      => is_numeric($payload['access_id'] ?? null) ? (int) $payload['access_id'] : 0,
            'tier_id'        => $tier->tierId(),
        ];
    }
}
