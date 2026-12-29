<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Forms\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Infrastructure\Repository\SqlNewsletterSharedConfigRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use PDO;

/**
 * Cryptographic CSPRNG token generator, SHA-256 hasher, anti-enumeration work equalizer,
 * stateless HMAC-SHA256 RFC 8058 One-Click signer/verifier, and direct email unsubscribe
 * confirmation token signer/verifier (`365d` default TTL, cross-tier shared secret aware).
 *
 * @package App\Modules\Cms\Start\Forms\Application\Service
 */
final readonly class CmsNewsletterTokenService
{
    private const string DOMAIN_ONE_CLICK = 'ammonly-shop-newsletter-oneclick-v1';
    private const string DOMAIN_UNSUB_CONFIRM = 'ammonly-shop-newsletter-unsub-confirm-v1';
    private const string DOMAIN_AUDIT_HASH = 'ammonly-shop-newsletter-audit-v1';
    public const string PURPOSE_ONE_CLICK = 'one_click';
    public const string PURPOSE_UNSUB_CONFIRM = 'unsub_confirm';
    private const int ONE_CLICK_MAX_AGE_SECONDS = 7776000;
    public const int DEFAULT_UNSUB_CONFIRM_MAX_AGE_SECONDS = 31536000;

    public function __construct(
        private ?string $explicitSecret = null,
        private ?PDO $pdo = null,
        private ?AppTier $tier = null,
    ) {
    }

    /**
     * Generates a 256-bit CSPRNG hex token and its SHA-256 database digest.
     *
     * @return array{raw: string, hash: string}
     */
    public function generateSingleUseToken(): array
    {
        $raw = bin2hex(random_bytes(32));

        return [
            'raw'  => $raw,
            'hash' => $this->hashToken($raw),
        ];
    }

    public function hashToken(string $rawToken): string
    {
        return hash('sha256', trim($rawToken));
    }

    public function isWellFormedRawToken(string $rawToken): bool
    {
        return preg_match('/^[a-f0-9]{64}$/', strtolower(trim($rawToken))) === 1;
    }

    public function hashIdentifierForAudit(string $value): string
    {
        return hash_hmac('sha256', strtolower(trim($value)), $this->resolveAuditKey());
    }

    /**
     * Executes deterministic dummy cryptographic work to equalize response timing on anti-enumeration paths.
     */
    public function performDummyAntiEnumerationWork(string $input): void
    {
        $digest = hash_hmac('sha256', 'dummy:' . strtolower(trim($input)), $this->resolveOneClickKey());
        if (hash_equals($digest, str_repeat('0', 64))) {
            $digest = '';
        }
    }

    /**
     * Issues a compact URL-safe stateless signed token for RFC 8058 `List-Unsubscribe` (`scope = '*'` or category).
     */
    public function createOneClickToken(string $email, string $scope = '*', ?int $issuedAt = null): string
    {
        return $this->signClaims($email, $scope, $issuedAt, self::PURPOSE_ONE_CLICK, $this->resolveOneClickKey());
    }

    /**
     * Verifies a stateless RFC 8058 One-Click token in constant time (`hash_equals`) with explicit purpose binding.
     *
     * @return array{email: string, scope: string, issued_at: int}|null
     */
    public function verifyOneClickToken(
        string $signedToken,
        ?int $now = null,
        ?int $maxAgeSeconds = null,
    ): ?array {
        $effectiveMaxAge = $maxAgeSeconds ?? $this->resolveConfiguredTtlSeconds(
            'cms.newsletter_one_click_ttl_days',
            90,
            self::ONE_CLICK_MAX_AGE_SECONDS
        );
        $decoded = $this->verifySignedTokenWithKey($signedToken, $this->resolveOneClickKey());

        return ($decoded !== null && ($decoded['p'] ?? '') === self::PURPOSE_ONE_CLICK)
            ? $this->validateDecodedClaims($decoded, $now ?? time(), max(60, $effectiveMaxAge))
            : null;
    }

    /**
     * Issues a stateless HMAC-SHA256 signed unsubscribe confirmation token (`GET` preview -> `POST` opt-out).
     */
    public function createUnsubscribeConfirmToken(string $email, string $scope = '*', ?int $issuedAt = null): string
    {
        return $this->signClaims(
            $email,
            $scope,
            $issuedAt,
            self::PURPOSE_UNSUB_CONFIRM,
            $this->resolveUnsubConfirmKey()
        );
    }

    /**
     * Verifies a stateless unsubscribe confirmation token (`365d` default TTL) in constant time.
     *
     * @return array{email: string, scope: string, issued_at: int}|null
     */
    public function verifyUnsubscribeConfirmToken(
        string $signedToken,
        ?int $maxAgeSeconds = null,
        ?int $now = null,
    ): ?array {
        $effectiveNow = $now ?? time();
        $effectiveMaxAge = $maxAgeSeconds ?? $this->resolveConfiguredTtlSeconds(
            'newsletter.unsubscribe_link_ttl_days',
            365,
            self::DEFAULT_UNSUB_CONFIRM_MAX_AGE_SECONDS
        );
        $decoded = $this->verifySignedTokenWithKey($signedToken, $this->resolveUnsubConfirmKey());
        if ($decoded !== null && ($decoded['p'] ?? '') === self::PURPOSE_UNSUB_CONFIRM) {
            return $this->validateDecodedClaims($decoded, $effectiveNow, max(60, $effectiveMaxAge));
        }

        return null;
    }

    private function resolveConfiguredTtlSeconds(string $settingKey, int $defaultDays, int $fallbackSeconds): int
    {
        $days = (int) RuntimeSettingResolver::getFloat(
            $settingKey,
            $this->pdo,
            $this->tier?->prefix(),
            (float) $defaultDays
        );

        return $days > 0 ? min(3650, $days) * 86400 : $fallbackSeconds;
    }

    private function signClaims(
        string $email,
        string $scope,
        ?int $issuedAt,
        ?string $purpose,
        string $signingKey,
    ): string {
        $cleanEmail = strtolower(trim($email));
        $cleanScope = trim($scope) !== '' ? strtolower(trim($scope)) : '*';
        $claims = [
            'e' => $cleanEmail,
            's' => $cleanScope,
            't' => $issuedAt ?? time(),
        ];
        if ($purpose !== null) {
            $claims['p'] = $purpose;
        }
        $payload = $this->base64UrlEncode((string) json_encode($claims, JSON_UNESCAPED_SLASHES));
        $sig = hash_hmac('sha256', $payload, $signingKey);

        return $payload . '.' . $sig;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function verifySignedTokenWithKey(string $signedToken, string $signingKey): ?array
    {
        $parts = explode('.', trim($signedToken), 2);
        if (count($parts) !== 2 || $parts[0] === '' || strlen($parts[1]) !== 64) {
            $this->performDummyAntiEnumerationWork($signedToken);

            return null;
        }

        $expectedSig = hash_hmac('sha256', $parts[0], $signingKey);
        if (!hash_equals($expectedSig, strtolower($parts[1]))) {
            return null;
        }

        $decodedJson = $this->base64UrlDecode($parts[0]);
        $decoded = $decodedJson !== null ? json_decode($decodedJson, true) : null;

        return is_array($decoded) ? $decoded : null;
    }

    private function resolveEffectiveExplicitKey(): ?string
    {
        if ($this->explicitSecret !== null && trim($this->explicitSecret) !== '') {
            return $this->explicitSecret;
        }
        if ($this->pdo !== null) {
            $shared = (new SqlNewsletterSharedConfigRepository($this->pdo))->readDecryptedSetting(
                $this->tier ?? CmsTierContext::tier(),
                SqlNewsletterSharedConfigRepository::SETTING_SIGNING_SECRET
            );
            if ($shared !== '') {
                return $shared;
            }
        }

        return null;
    }

    private function resolveOneClickKey(): string
    {
        return AppSecretKeyResolver::resolveDomainSigningKey(
            domainInfo: self::DOMAIN_ONE_CLICK,
            dedicatedEnvKeys: ['SHOP_NEWSLETTER_SECRET'],
            explicitKey: $this->resolveEffectiveExplicitKey()
        );
    }

    private function resolveUnsubConfirmKey(): string
    {
        return AppSecretKeyResolver::resolveDomainSigningKey(
            domainInfo: self::DOMAIN_UNSUB_CONFIRM,
            dedicatedEnvKeys: ['SHOP_NEWSLETTER_SECRET'],
            explicitKey: $this->resolveEffectiveExplicitKey()
        );
    }

    private function resolveAuditKey(): string
    {
        return AppSecretKeyResolver::resolveDomainSigningKey(
            domainInfo: self::DOMAIN_AUDIT_HASH,
            dedicatedEnvKeys: ['SHOP_NEWSLETTER_SECRET'],
            explicitKey: $this->resolveEffectiveExplicitKey()
        );
    }

    /**
     * @param array<string, mixed> $claims
     * @return array{email: string, scope: string, issued_at: int}|null
     */
    private function validateDecodedClaims(array $claims, int $now, int $maxAgeSeconds): ?array
    {
        $email = strtolower(trim((string) ($claims['e'] ?? '')));
        $scope = strtolower(trim((string) ($claims['s'] ?? '*')));
        $issuedAt = (int) ($claims['t'] ?? 0);

        $isEmailValid = filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
        $isTimeValid = $issuedAt > 0
            && ($now - $issuedAt) <= $maxAgeSeconds
            && ($issuedAt - $now) <= 300;
        if (!$isEmailValid || !$isTimeValid) {
            return null;
        }

        return [
            'email'     => $email,
            'scope'     => $scope !== '' ? $scope : '*',
            'issued_at' => $issuedAt,
        ];
    }

    private function base64UrlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $encoded): ?string
    {
        $remainder = strlen($encoded) % 4;
        $padded = $remainder > 0 ? $encoded . str_repeat('=', 4 - $remainder) : $encoded;
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);

        return is_string($decoded) ? $decoded : null;
    }
}
