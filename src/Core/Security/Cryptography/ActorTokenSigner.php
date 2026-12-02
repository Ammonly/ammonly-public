<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Cryptography;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Utils\JsonArrayHelper;
use Yiisoft\Json\Json;
use Yiisoft\Strings\StringHelper;

/**
 * Asymmetric Ed25519 signer and verifier for inter-tier user actor identity tokens (OWASP ASVS 5.0 V9.1 & V9.2).
 *
 * Supports both `ext-sodium` and RFC 8410 `ext-openssl` Ed25519 with identical raw 32-byte keys & 64-byte signatures.
 */
final readonly class ActorTokenSigner
{
    public const int DEFAULT_TTL_SECONDS = 60;
    public const int ED25519_SEED_BYTES = Ed25519KeyBridge::SEED_BYTES;
    public const int ED25519_PUBLIC_BYTES = Ed25519KeyBridge::PUBLIC_BYTES;
    public const int ED25519_SIGNATURE_BYTES = Ed25519KeyBridge::SIGNATURE_BYTES;
    private const int MAX_TTL_SECONDS = 3600;
    private const int MAX_FUTURE_SKEW_SECONDS = 60;
    private const string WIRE_VERSION = 'v2';
    private const string DEFAULT_ISSUER = 'panel';
    private const string DEFAULT_AUDIENCE = 'any';

    private ?string $privateSeedBytes;
    private string $publicKeyBytes;

    public function __construct(
        ?string $secretKey = null,
        ?string $rawPrivateSeedOrSk = null,
        ?string $rawEd25519PublicKey = null,
    ) {
        if ($rawEd25519PublicKey !== null) {
            $this->privateSeedBytes = Ed25519KeyBridge::normalizeOptionalPrivateSeed($rawPrivateSeedOrSk);
            $this->publicKeyBytes = Ed25519KeyBridge::validatePublicKeyBytes($rawEd25519PublicKey);

            return;
        }

        $seedMaterial = $this->resolveSeedMaterial($secretKey);
        $seed = hash_hkdf('sha256', $seedMaterial, self::ED25519_SEED_BYTES, 'ammonly-actor-ed25519-v2');
        $this->privateSeedBytes = $seed;
        $this->publicKeyBytes = Ed25519KeyBridge::derivePublicKeyFromSeed($seed);
    }

    /**
     * @return array{private_key: string, public_key: string}
     */
    public static function generateEd25519Keypair(): array
    {
        $seed = random_bytes(self::ED25519_SEED_BYTES);

        return [
            'private_key' => base64_encode($seed),
            'public_key'  => base64_encode(Ed25519KeyBridge::derivePublicKeyFromSeed($seed)),
        ];
    }

    public static function forPanelKeypair(string $privateKeyBase64, string $publicKeyBase64): self
    {
        $priv = base64_decode(trim($privateKeyBase64), true);
        $pub = base64_decode(trim($publicKeyBase64), true);
        if ($priv === false || $pub === false) {
            throw ActorTokenConfigurationException::invalidEd25519KeyMaterial('Base64 decoding failed.');
        }

        return new self(null, $priv, $pub);
    }

    public static function forPublicVerifier(string $panelPublicKeyBase64): self
    {
        $pub = base64_decode(trim($panelPublicKeyBase64), true);
        if ($pub === false) {
            throw ActorTokenConfigurationException::invalidEd25519KeyMaterial('Public key base64 decoding failed.');
        }

        return new self(null, null, $pub);
    }

    public function canSign(): bool
    {
        return $this->privateSeedBytes !== null;
    }

    public function exportPublicKeyBase64(): string
    {
        return base64_encode($this->publicKeyBytes);
    }

    public function createToken(
        int $userId,
        int $profileId,
        int $tierId,
        string $sessionId = '',
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        ?int $nowTime = null,
        bool $isSuperuser = false,
    ): string {
        return $this->issueSignedPayload($userId, $profileId, $tierId, [
            'sid' => $sessionId,
            'ttl' => $ttlSeconds,
            'now' => $nowTime,
            'su'  => $isSuperuser,
            'aud' => self::DEFAULT_AUDIENCE,
            'iss' => self::DEFAULT_ISSUER,
        ]);
    }

    /**
     * Issues a short-lived Ed25519 actor token bound to a specific target tier audience (`aud`) per ASVS 5.0 V9.2.
     */
    public function createAudienceBoundToken(
        int $userId,
        int $profileId,
        int $tierId,
        string $audience,
        string $issuer = self::DEFAULT_ISSUER,
        string $sessionId = '',
        bool $isSuperuser = false,
    ): string {
        return $this->issueSignedPayload($userId, $profileId, $tierId, [
            'sid' => $sessionId,
            'ttl' => self::DEFAULT_TTL_SECONDS,
            'now' => null,
            'su'  => $isSuperuser,
            'aud' => $audience,
            'iss' => $issuer,
        ]);
    }

    /**
     * @return array{
     *     user_id: int,
     *     profile_id: int,
     *     tier_id: int,
     *     session_id: string,
     *     is_superuser: bool,
     *     iss: string,
     *     aud: string,
     *     jti: string
     * }|null
     */
    public function verifyToken(
        string $token,
        ?int $nowTime = null,
        ?string $expectedAudience = null,
    ): ?array {
        $decoded = $this->verifyAndDecodePayload($token);
        if ($decoded === null || !$this->areClaimsValid($decoded, $nowTime ?? time(), $expectedAudience)) {
            return null;
        }

        return [
            'user_id'      => (int) ($decoded['uid'] ?? 0),
            'profile_id'   => (int) ($decoded['pid'] ?? 0),
            'tier_id'      => (int) ($decoded['tid'] ?? 0),
            'session_id'   => (string) ($decoded['sid'] ?? ''),
            'is_superuser' => !empty($decoded['su']) && $decoded['iss'] === self::DEFAULT_ISSUER,
            'iss'          => (string) $decoded['iss'],
            'aud'          => (string) $decoded['aud'],
            'jti'          => (string) $decoded['jti'],
        ];
    }

    /**
     * @param array<string, int|string> $claims
     */
    private function signClaimsEnvelope(array $claims): string
    {
        if ($this->privateSeedBytes === null) {
            throw ActorTokenConfigurationException::verifierOnlyCannotSign();
        }

        $encodedPayload = rtrim(StringHelper::base64UrlEncode(Json::encode($claims)), '=');
        $signingInput = self::WIRE_VERSION . '.' . $encodedPayload;
        $rawSig = Ed25519KeyBridge::signDetached($signingInput, $this->privateSeedBytes);

        return $signingInput . '.' . rtrim(StringHelper::base64UrlEncode($rawSig), '=');
    }

    /**
     * @param array<string, mixed> $options
     */
    private function issueSignedPayload(int $userId, int $profileId, int $tierId, array $options): string
    {
        $now = is_int($options['now'] ?? null) ? $options['now'] : time();
        $rawTtl = is_int($options['ttl'] ?? null) ? $options['ttl'] : self::DEFAULT_TTL_SECONDS;
        $clampedTtl = max(10, min(self::MAX_TTL_SECONDS, $rawTtl));
        $rawAud = strtolower(trim((string) ($options['aud'] ?? '')));
        $rawIss = strtolower(trim((string) ($options['iss'] ?? '')));

        return $this->signClaimsEnvelope([
            'iss' => $rawIss !== '' ? $rawIss : self::DEFAULT_ISSUER,
            'aud' => $rawAud !== '' ? $rawAud : self::DEFAULT_AUDIENCE,
            'jti' => bin2hex(random_bytes(16)),
            'uid' => $userId,
            'pid' => $profileId,
            'tid' => $tierId,
            'sid' => (string) ($options['sid'] ?? ''),
            'su'  => !empty($options['su']) ? 1 : 0,
            'iat' => $now,
            'exp' => $now + $clampedTtl,
        ]);
    }

    /** @return array<string, mixed>|null */
    private function verifyAndDecodePayload(string $token): ?array
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 3 || $parts[0] !== self::WIRE_VERSION || $parts[1] === '' || $parts[2] === '') {
            return null;
        }

        $rawSig = StringHelper::base64UrlDecode($parts[2]);
        $signingInput = self::WIRE_VERSION . '.' . $parts[1];
        $sigOk = strlen($rawSig) === self::ED25519_SIGNATURE_BYTES
            && Ed25519KeyBridge::verifyDetached($signingInput, $rawSig, $this->publicKeyBytes);
        if (!$sigOk) {
            return null;
        }

        $decoded = JsonArrayHelper::decode(StringHelper::base64UrlDecode($parts[1]));

        return $decoded !== [] ? $decoded : null;
    }

    /** @param array<string, mixed> $claims */
    private function areClaimsValid(array $claims, int $now, ?string $expectedAudience): bool
    {
        if (!$this->hasValidTimestampsAndHeaders($claims, $now)) {
            return false;
        }
        $cleanExpected = strtolower(trim((string) $expectedAudience));
        if ($cleanExpected === '') {
            return true;
        }

        return $this->matchesExpectedAudience($cleanExpected, strtolower(trim((string) ($claims['aud'] ?? ''))));
    }

    private function matchesExpectedAudience(string $cleanExpected, string $aud): bool
    {
        if ($aud === '' || $aud === self::DEFAULT_AUDIENCE) {
            return false;
        }

        return hash_equals($cleanExpected, $aud)
            || (!str_contains($cleanExpected, ':') && str_starts_with($aud, $cleanExpected . ':'));
    }

    /** @param array<string, mixed> $claims */
    private function hasValidTimestampsAndHeaders(array $claims, int $now): bool
    {
        $exp = (int) ($claims['exp'] ?? 0);
        $iat = (int) ($claims['iat'] ?? 0);
        $iss = trim((string) ($claims['iss'] ?? ''));
        $aud = trim((string) ($claims['aud'] ?? ''));
        $jti = trim((string) ($claims['jti'] ?? ''));
        $workloadNames = array_values(array_filter(
            TierRegistry::names(),
            static fn(string $n): bool => $n !== self::DEFAULT_ISSUER
        ));
        $validSelfLoop = in_array($iss, $workloadNames, true) && $iss === $aud;

        return $exp >= $now
            && $iat > 0
            && $iat <= ($now + self::MAX_FUTURE_SKEW_SECONDS)
            && ($iss === self::DEFAULT_ISSUER || $validSelfLoop)
            && $jti !== '';
    }

    private function resolveSeedMaterial(?string $explicitKey): string
    {
        return AppSecretKeyResolver::resolveDomainSigningKey(
            domainInfo: 'ammonly-actor-token-signing-v1',
            dedicatedEnvKeys: ['AMMONLY_ACTOR_SIGNING_KEY'],
            explicitKey: $explicitKey,
            missingErrorMessage: 'Actor signing key is not configured and config/settings/security.php is missing.'
        );
    }
}
