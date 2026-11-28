<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Oidc;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\NonceCacheInterface;
use App\Core\Security\Sso\Domain\Model\FederatedIdentityClaims;
use App\Core\Security\Sso\Domain\Model\SsoProviderConfig;
use App\Core\Time\Domain\Contract\NtpTimeSyncServiceInterface;
use UnexpectedValueException;

/**
 * Validates OIDC ID Token and Back-Channel Logout 1.0 claims (`iss`, `aud`, `azp`, `exp`, `iat`,
 * `nbf`, `nonce`, `auth_time`) and maps raw JSON claims into `FederatedIdentityClaims`.
 */
final readonly class OidcClaimsValidator
{
    private const int CLOCK_SKEW_SECONDS = 60;
    private const int STEP_UP_MAX_AGE_SECONDS = 300;
    private const string BACKCHANNEL_EVENT_URI = 'http://schemas.openid.net/event/backchannel-logout';

    public function __construct(
        private NtpTimeSyncServiceInterface $ntpClock,
        private ?NonceCacheInterface $nonceCache = null
    ) {
    }

    /**
     * Validates standard OIDC Core 1.0 §3.1.3.7 ID Token claims.
     *
     * @param array<string, mixed> $claims
     */
    public function validateIdTokenClaims(
        array $claims,
        string $expectedIssuer,
        string $expectedClientId,
        string $expectedNonceHash,
        ?int $stepUpUserId
    ): void {
        if ($this->extractNonEmptyString($claims, 'sub') === null) {
            throw new UnexpectedValueException('OIDC ID Token is missing mandatory sub claim.');
        }

        $this->assertIssuerAndAudience($claims, $expectedIssuer, $expectedClientId);
        $this->assertTimestamps($claims);

        $tokenNonce = is_string($claims['nonce'] ?? null) ? $claims['nonce'] : '';
        if ($expectedNonceHash === '' || $tokenNonce === ''
            || !hash_equals($expectedNonceHash, hash('sha256', $tokenNonce))) {
            throw new UnexpectedValueException('OIDC ID Token nonce verification failed.');
        }

        if ($stepUpUserId !== null) {
            if (!isset($claims['auth_time']) || !is_numeric($claims['auth_time'])) {
                throw new UnexpectedValueException('OIDC step-up authentication requires a numeric auth_time claim.');
            }
            $now = $this->ntpClock->getAdjustedTimestamp();
            if (((int) $claims['auth_time']) < ($now - self::STEP_UP_MAX_AGE_SECONDS - self::CLOCK_SKEW_SECONDS)) {
                throw new UnexpectedValueException('OIDC step-up authentication auth_time is stale.');
            }
        }
    }

    /**
     * Validates OIDC Back-Channel Logout 1.0 §2.6 `logout_token` claims.
     *
     * @param array<string, mixed> $claims
     * @return array{sub: string|null, sid: string|null}
     */
    public function validateLogoutTokenClaims(
        array $claims,
        string $expectedIssuer,
        string $expectedClientId
    ): array {
        $this->assertIssuerAndAudience($claims, $expectedIssuer, $expectedClientId);
        $this->assertTimestamps($claims);

        if (array_key_exists('nonce', $claims)) {
            throw new UnexpectedValueException('OIDC Back-Channel Logout token must not contain a nonce claim.');
        }

        $this->assertLogoutReplayNonce($claims, $expectedIssuer);

        $events = $claims['events'] ?? null;
        if (!is_array($events) || !is_array($events[self::BACKCHANNEL_EVENT_URI] ?? null)) {
            throw new UnexpectedValueException('OIDC Back-Channel Logout token is missing required events claim.');
        }

        $sub = $this->extractNonEmptyString($claims, 'sub');
        $sid = $this->extractNonEmptyString($claims, 'sid');
        if ($sub === null && $sid === null) {
            throw new UnexpectedValueException('OIDC Back-Channel Logout token must include sub or sid.');
        }

        return ['sub' => $sub, 'sid' => $sid];
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function assertLogoutReplayNonce(array $claims, string $expectedIssuer): void
    {
        if ($this->nonceCache === null) {
            return;
        }

        $jti = $this->extractNonEmptyString($claims, 'jti') ?? '';
        if ($jti === '') {
            throw new UnexpectedValueException('OIDC Back-Channel Logout token is missing required jti claim.');
        }

        $ttl = max(60, ((int) $claims['exp']) - $this->ntpClock->getAdjustedTimestamp() + self::CLOCK_SKEW_SECONDS);
        if (!$this->nonceCache->recordNonce('oidc_bcl_' . $expectedIssuer . '_' . $jti, $ttl)) {
            throw new UnexpectedValueException('OIDC Back-Channel Logout token replay detected.');
        }
    }

    /**
     * Maps raw verified OIDC claims into normalized `FederatedIdentityClaims`.
     *
     * @param array<string, mixed> $claims
     */
    public function mapToFederatedClaims(
        SsoProviderConfig $provider,
        array $claims,
        ?string $returnPath,
        ?int $stepUpUserId
    ): FederatedIdentityClaims {
        $map = $provider->attributeMapping;
        $emailKey = $map['email'] ?? 'email';
        $verifiedKey = $map['email_verified'] ?? 'email_verified';
        $firstKey = $map['first_name'] ?? 'given_name';
        $lastKey = $map['last_name'] ?? 'family_name';
        $userKey = $map['preferred_username'] ?? 'preferred_username';
        $groupsKey = $map['groups'] ?? 'groups';

        $email = $this->extractNonEmptyString($claims, $emailKey);
        $rawVerified = $claims[$verifiedKey] ?? false;
        $verified = $rawVerified === true || $rawVerified === 'true' || $rawVerified === 1 || $rawVerified === '1';

        return new FederatedIdentityClaims(
            subject: trim((string) $claims['sub']),
            email: $email,
            emailVerified: $verified,
            firstName: is_string($claims[$firstKey] ?? null) ? trim($claims[$firstKey]) : null,
            lastName: is_string($claims[$lastKey] ?? null) ? trim($claims[$lastKey]) : null,
            preferredUsername: is_string($claims[$userKey] ?? null) ? trim($claims[$userKey]) : null,
            groups: $this->extractStringList($claims[$groupsKey] ?? null),
            amr: $this->extractStringList($claims['amr'] ?? null),
            authnContextClassRef: is_string($claims['acr'] ?? null) ? $claims['acr'] : null,
            sessionIndex: $this->extractNonEmptyString($claims, 'sid'),
            returnPath: $returnPath,
            stepUpUserId: $stepUpUserId
        );
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function extractNonEmptyString(array $claims, string $key): ?string
    {
        $val = $claims[$key] ?? null;
        return is_string($val) && trim($val) !== '' ? trim($val) : null;
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function assertIssuerAndAudience(
        array $claims,
        string $expectedIssuer,
        string $expectedClientId
    ): void {
        $iss = is_string($claims['iss'] ?? null) ? rtrim(trim($claims['iss']), '/') : '';
        if ($iss === '' || !hash_equals(rtrim(trim($expectedIssuer), '/'), $iss)) {
            throw new UnexpectedValueException('OIDC token issuer mismatch.');
        }

        $audList = $this->extractAudienceList($claims['aud'] ?? null);
        if (!in_array($expectedClientId, $audList, true)) {
            throw new UnexpectedValueException('OIDC token audience does not include configured client_id.');
        }
        if (count($audList) > 1) {
            $azp = is_string($claims['azp'] ?? null) ? $claims['azp'] : '';
            if (!hash_equals($expectedClientId, $azp)) {
                throw new UnexpectedValueException('OIDC multi-audience token azp claim does not match client_id.');
            }
        }
    }

    /**
     * @return array<int|string, mixed>
     */
    private function extractAudienceList(mixed $aud): array
    {
        if (is_string($aud)) {
            return [$aud];
        }

        return is_array($aud) ? $aud : [];
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function assertTimestamps(array $claims): void
    {
        $now = $this->ntpClock->getAdjustedTimestamp();
        if (!isset($claims['exp']) || !is_numeric($claims['exp'])
            || ((int) $claims['exp']) <= ($now - self::CLOCK_SKEW_SECONDS)) {
            throw new UnexpectedValueException('OIDC token has expired.');
        }
        if (isset($claims['iat']) && is_numeric($claims['iat'])
            && ((int) $claims['iat']) > ($now + self::CLOCK_SKEW_SECONDS)) {
            throw new UnexpectedValueException('OIDC token iat is in the future beyond clock skew tolerance.');
        }
        if (isset($claims['nbf']) && is_numeric($claims['nbf'])
            && ((int) $claims['nbf']) > ($now + self::CLOCK_SKEW_SECONDS)) {
            throw new UnexpectedValueException('OIDC token is not yet valid (nbf).');
        }
    }

    /**
     * @return list<string>
     */
    private function extractStringList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $items = [];
        foreach ($raw as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $items[] = trim($entry);
            }
        }

        return $items;
    }
}
