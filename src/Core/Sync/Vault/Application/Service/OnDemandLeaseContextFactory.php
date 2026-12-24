<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Vault\Application\Security\ShareGrantEnvelopeSigner;
use App\Core\Sync\Vault\Domain\Model\OnDemandLeaseContext;
use App\Core\Sync\Vault\Domain\Model\OnDemandPrincipalType;
use App\Core\Sync\Vault\Infrastructure\Repository\SqlOnDemandLeaseRepository;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use Yiisoft\Session\SessionInterface;

/**
 * Resolves or issues active `OnDemandLeaseContext` instances for authenticated customer sessions
 * (`OnDemandPrincipalType::AuthenticatedSession`) and statelessly verified dedicated share links
 * (`OnDemandPrincipalType::DedicatedLink`).
 *
 * @package App\Core\Sync\Vault\Application\Service
 */
final readonly class OnDemandLeaseContextFactory
{
    public const string SETTING_SESSION_TTL = 'sync.on_demand_session_lease_ttl_seconds';
    public const string SETTING_LINK_TTL = 'sync.on_demand_link_lease_ttl_seconds';
    private const int DEFAULT_SESSION_TTL = 1800;
    private const int DEFAULT_LINK_TTL = 900;
    private const string TS_MICRO = 'Y-m-d H:i:s.u';

    private SqlOnDemandLeaseRepository $leaseRepo;

    public function __construct(
        private PDO $pdo,
        ?SqlOnDemandLeaseRepository $leaseRepo = null,
    ) {
        $this->leaseRepo = $leaseRepo ?? new SqlOnDemandLeaseRepository($this->pdo);
    }

    /**
     * Verifies the authenticated customer session against `{prefix}mod_users_records`,
     * `{prefix}logs_user_auth_records`, and `{prefix}mod_user_sessions` (`ended_at IS NULL`),
     * returning the active lease or issuing a new `pending` hydration lease + outbox request.
     */
    public function resolveOrIssueSessionLease(
        AppTier $tier,
        ?SessionInterface $session,
        ?int $customerId,
    ): ?OnDemandLeaseContext {
        $rawSessionId = ($session !== null && $session->isActive()) ? (string) ($session->getId() ?? '') : '';
        $rawAuthLog = $session?->get('auth_log_id');
        $authLogId = (is_numeric($rawAuthLog) && (int) $rawAuthLog > 0) ? (int) $rawAuthLog : null;
        $verifiedEmail = ($customerId !== null && $customerId > 0)
            ? $this->leaseRepo->verifyActiveUserAndSession($tier, $customerId, $authLogId, $rawSessionId)
            : null;
        if ($customerId === null || $customerId <= 0 || $verifiedEmail === null) {
            return null;
        }

        $sessionHash = self::computeSessionHash($rawSessionId, $customerId, $authLogId);
        $existing = $this->leaseRepo->findActiveSessionLease($tier, $customerId, $sessionHash);
        if ($existing !== null) {
            return $existing;
        }

        $ttl = max(60, min(86400, (int) RuntimeSettingResolver::getFloat(
            self::SETTING_SESSION_TTL,
            $this->pdo,
            $tier->prefix(),
            (float) self::DEFAULT_SESSION_TTL
        )));
        $expiresAt = gmdate(self::TS_MICRO, time() + $ttl);

        return $this->leaseRepo->createPendingLeaseWithOutboxRequest($tier, [
            'principal_type'  => OnDemandPrincipalType::AuthenticatedSession,
            'actor_id'        => $customerId,
            'actor_email'     => $verifiedEmail,
            'session_id_hash' => $sessionHash,
            'auth_log_id'     => $authLogId,
            'expires_at'      => $expiresAt,
        ], [
            'actor_email'     => $verifiedEmail,
            'source_actor_id' => $customerId,
            'modules'         => [],
        ]);
    }

    /**
     * Resolves an existing active dedicated-link lease or issues a new `pending` lease
     * (encrypting `$plainPassword` into an AES-256-GCM envelope when `$plainPassword !== null`).
     *
     * @param array{
     *     selector: string,
     *     verifier: string,
     *     expires_at_unix: int,
     *     grant_kind: string,
     *     requires_password: bool
     * } $verifiedClaims
     */
    public function resolveOrIssueDedicatedLinkLease(
        AppTier $tier,
        array $verifiedClaims,
        ?SessionInterface $session = null,
        ?string $plainPassword = null,
        ?ShareGrantEnvelopeSigner $signer = null,
    ): ?OnDemandLeaseContext {
        $rawSessionId = ($session !== null && $session->isActive()) ? (string) ($session->getId() ?? '') : '';
        $sessionHash = $rawSessionId !== ''
            ? hash('sha256', $rawSessionId)
            : hash('sha256', 'dedicated_link:' . $verifiedClaims['selector']);
        $existing = $this->leaseRepo->findActiveDedicatedLinkLease(
            $tier,
            $verifiedClaims['selector'],
            $verifiedClaims['requires_password'] ? $sessionHash : null
        );
        if ($existing !== null && (!$existing->isDenied() || $plainPassword === null)) {
            return $existing;
        }
        if ($verifiedClaims['requires_password'] && ($plainPassword === null || trim($plainPassword) === '')) {
            return null;
        }

        $ttl = max(60, min(7200, (int) RuntimeSettingResolver::getFloat(
            self::SETTING_LINK_TTL,
            $this->pdo,
            $tier->prefix(),
            (float) self::DEFAULT_LINK_TTL
        )));
        $effectiveExpUnix = min($verifiedClaims['expires_at_unix'], time() + $ttl);
        $expiresAt = gmdate(self::TS_MICRO, max(time() + 30, $effectiveExpUnix));
        $leaseUuid = self::generateUuidV4();
        $pwEnvelope = null;
        if ($verifiedClaims['requires_password'] && $plainPassword !== null) {
            $envSigner = $signer ?? new ShareGrantEnvelopeSigner();
            $pwEnvelope = $envSigner->encryptPasswordEnvelope($plainPassword, $verifiedClaims['selector'], $leaseUuid);
        }

        return $this->leaseRepo->createPendingLeaseWithOutboxRequest($tier, [
            'lease_uuid'      => $leaseUuid,
            'principal_type'  => OnDemandPrincipalType::DedicatedLink,
            'grant_selector'  => $verifiedClaims['selector'],
            'grant_kind'      => $verifiedClaims['grant_kind'],
            'session_id_hash' => $sessionHash,
            'expires_at'      => $expiresAt,
        ], [
            'grant_selector'    => $verifiedClaims['selector'],
            'token_verifier'    => $verifiedClaims['verifier'],
            'grant_kind'        => $verifiedClaims['grant_kind'],
            'password_envelope' => $pwEnvelope,
        ]);
    }

    public static function computeSessionHash(string $rawSessionId, int $actorId, ?int $authLogId): string
    {
        $seed = $rawSessionId !== '' ? $rawSessionId : sprintf('actor:%d:auth:%d', $actorId, $authLogId ?? 0);

        return hash('sha256', $seed);
    }

    private static function generateUuidV4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
