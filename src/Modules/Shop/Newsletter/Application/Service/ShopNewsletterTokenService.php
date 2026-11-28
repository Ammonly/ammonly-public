<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Newsletter\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\AppSecretKeyResolver;

/**
 * Cryptographic CSPRNG token generator, SHA-256 hasher, anti-enumeration work equalizer,
 * and stateless HMAC-SHA256 RFC 8058 One-Click Unsubscribe signer/verifier.
 *
 * @package App\Modules\Shop\Newsletter\Application\Service
 */
final readonly class ShopNewsletterTokenService
{
    private const string DOMAIN_ONE_CLICK = 'ammonly-shop-newsletter-oneclick-v1';
    private const string DOMAIN_AUDIT_HASH = 'ammonly-shop-newsletter-audit-v1';
    private const int ONE_CLICK_MAX_AGE_SECONDS = 7776000;

    public function __construct(
        private ?string $explicitSecret = null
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
        $cleanEmail = strtolower(trim($email));
        $cleanScope = trim($scope) !== '' ? strtolower(trim($scope)) : '*';
        $ts = $issuedAt ?? time();
        $payload = $this->base64UrlEncode((string) json_encode([
            'e' => $cleanEmail,
            's' => $cleanScope,
            't' => $ts,
        ], JSON_UNESCAPED_SLASHES));
        $sig = hash_hmac('sha256', $payload, $this->resolveOneClickKey());

        return $payload . '.' . $sig;
    }

    /**
     * Verifies a stateless RFC 8058 One-Click token in constant time (`hash_equals`).
     *
     * @return array{email: string, scope: string, issued_at: int}|null
     */
    public function verifyOneClickToken(string $signedToken, ?int $now = null): ?array
    {
        $parts = explode('.', trim($signedToken), 2);
        if (count($parts) !== 2 || $parts[0] === '' || strlen($parts[1]) !== 64) {
            $this->performDummyAntiEnumerationWork($signedToken);
            return null;
        }

        $decoded = $this->verifyAndDecodePayload($parts[0], $parts[1]);

        return $decoded !== null ? $this->validateDecodedOneClickClaims($decoded, $now ?? time()) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function verifyAndDecodePayload(string $payloadB64, string $providedSig): ?array
    {
        $expectedSig = hash_hmac('sha256', $payloadB64, $this->resolveOneClickKey());
        if (!hash_equals($expectedSig, strtolower($providedSig))) {
            return null;
        }

        $decodedJson = $this->base64UrlDecode($payloadB64);
        $decoded = $decodedJson !== null ? json_decode($decodedJson, true) : null;

        return is_array($decoded) ? $decoded : null;
    }

    private function resolveOneClickKey(): string
    {
        return AppSecretKeyResolver::resolveDomainSigningKey(
            domainInfo: self::DOMAIN_ONE_CLICK,
            dedicatedEnvKeys: ['SHOP_NEWSLETTER_SECRET'],
            explicitKey: $this->explicitSecret
        );
    }

    private function resolveAuditKey(): string
    {
        return AppSecretKeyResolver::resolveDomainSigningKey(
            domainInfo: self::DOMAIN_AUDIT_HASH,
            dedicatedEnvKeys: ['SHOP_NEWSLETTER_SECRET'],
            explicitKey: $this->explicitSecret
        );
    }

    /**
     * @param array<string, mixed> $claims
     * @return array{email: string, scope: string, issued_at: int}|null
     */
    private function validateDecodedOneClickClaims(array $claims, int $now): ?array
    {
        $email = strtolower(trim((string) ($claims['e'] ?? '')));
        $scope = strtolower(trim((string) ($claims['s'] ?? '*')));
        $issuedAt = (int) ($claims['t'] ?? 0);

        $isEmailValid = filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
        $isTimeValid = $issuedAt > 0 && ($now - $issuedAt) <= self::ONE_CLICK_MAX_AGE_SECONDS;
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
