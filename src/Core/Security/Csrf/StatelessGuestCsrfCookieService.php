<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Csrf;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Exception\SystemConfigurationException;
use App\Core\Memory\Domain\Contract\RequestMemoryResettableInterface;
use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Http\HttpCookieBuilder;
use App\Core\Tier\Domain\Model\AppTier;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Csrf\CsrfTokenInterface;
use Yiisoft\Csrf\MaskedCsrfToken;

/**
 * Stateless HKDF-HMAC Signed Pre-Session Guest CSRF Cookie Service.
 *
 * Issues and verifies tier-isolated host-only pre-session CSRF cookies (`__Host-ammonly_<tier>_csrf`
 * over HTTPS, `ammonly_<tier>_csrf` over plain HTTP) so cookieless anonymous GET requests never open
 * PHP sessions or insert guest rows into `{prefix}mod_user_sessions` while retaining full BREACH-masked
 * OWASP ASVS v5 Signed Double-Submit Cookie protection.
 */
final class StatelessGuestCsrfCookieService implements RequestMemoryResettableInterface
{
    public const int DEFAULT_TTL_SECONDS = 43200;
    private const int MAX_CLOCK_SKEW_SECONDS = 60;
    private const string HEX_256_REGEX = '/\A[a-f0-9]{64}\z/';

    private static ?string $ephemeralFallbackKey = null;

    private ?ServerRequestInterface $activeRequest = null;
    private ?string $resolvedNonce = null;
    private ?string $pendingCookieEnvelope = null;
    private bool $tokenAccessedInRequest = false;

    public function __construct(
        private readonly AppTier $tier,
        private readonly bool $useHostCookiePrefix = true,
        private readonly int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        private readonly ?string $explicitSigningKey = null,
    ) {
    }

    public function resetRequestMemory(): void
    {
        $this->endRequest();
    }

    public function beginRequest(ServerRequestInterface $request): void
    {
        $this->activeRequest = $request;
        $this->resolvedNonce = null;
        $this->pendingCookieEnvelope = null;
        $this->tokenAccessedInRequest = false;
    }

    public function endRequest(): void
    {
        $this->activeRequest = null;
        $this->resolvedNonce = null;
        $this->pendingCookieEnvelope = null;
        $this->tokenAccessedInRequest = false;
    }

    public function cookieName(bool $isHttps): string
    {
        $base = 'ammonly_' . $this->tier->value . '_csrf';

        return ($isHttps && $this->useHostCookiePrefix)
            ? AppTier::HOST_COOKIE_PREFIX . $base
            : $base;
    }

    /**
     * Extracts and cryptographically verifies an existing guest CSRF nonce from the incoming request cookie.
     */
    public function getExistingToken(): ?string
    {
        $isHttps = $this->isCurrentRequestHttps();
        $cookies = $this->activeRequest !== null ? $this->activeRequest->getCookieParams() : $_COOKIE;
        $rawCookie = $cookies[$this->cookieName($isHttps)] ?? null;

        return (is_string($rawCookie) && trim($rawCookie) !== '')
            ? $this->parseVerifiedNonce(trim($rawCookie))
            : null;
    }

    /**
     * Returns the verified existing guest CSRF nonce or mints a fresh signed cookie envelope in memory.
     */
    public function getOrIssueToken(): string
    {
        $this->tokenAccessedInRequest = true;
        if ($this->resolvedNonce !== null) {
            return $this->resolvedNonce;
        }

        $existing = $this->getExistingToken();
        if ($existing !== null) {
            $this->resolvedNonce = $existing;

            return $existing;
        }

        return $this->regenerateToken();
    }

    /**
     * Rotates the guest CSRF nonce and queues a fresh `Set-Cookie` envelope for the current response.
     */
    public function regenerateToken(): string
    {
        $this->tokenAccessedInRequest = true;
        $nonce = bin2hex(random_bytes(32));
        $issuedAt = time();
        $mac = $this->computeMac($nonce, $issuedAt, $this->resolvePrimarySigningKey());

        $this->resolvedNonce = $nonce;
        $this->pendingCookieEnvelope = sprintf('%s.%d.%s', $nonce, $issuedAt, $mac);

        return $nonce;
    }

    /**
     * Validates a submitted raw or BREACH-masked token strictly against an existing verified guest CSRF cookie.
     */
    public function validateSubmittedToken(string $submittedToken): bool
    {
        $existingNonce = $submittedToken !== '' ? $this->getExistingToken() : null;
        if ($existingNonce === null) {
            return false;
        }

        return hash_equals($existingNonce, $submittedToken)
            || $this->unmaskAndVerify($existingNonce, $submittedToken);
    }

    /**
     * Attaches a newly minted guest CSRF cookie (or expires it once authenticated) on the outbound response.
     */
    public function finalizeResponse(
        ServerRequestInterface $request,
        ResponseInterface $response,
        bool $hasAuthenticatedActor,
    ): ResponseInterface {
        $isHttps = ClientIpResolver::isHttps($request);
        $name = $this->cookieName($isHttps);
        $cookies = $request->getCookieParams();
        $hadIncomingCookie = isset($cookies[$name]) && is_string($cookies[$name]) && $cookies[$name] !== '';

        if ($hasAuthenticatedActor) {
            return $hadIncomingCookie
                ? $response->withAddedHeader('Set-Cookie', HttpCookieBuilder::expire($name, $isHttps, '/', 'Lax', true))
                : $response;
        }

        if ($this->pendingCookieEnvelope !== null) {
            $response = $response->withAddedHeader(
                'Set-Cookie',
                HttpCookieBuilder::build(
                    name: $name,
                    value: $this->pendingCookieEnvelope,
                    secure: $isHttps,
                    maxAge: $this->ttlSeconds,
                    path: '/',
                    sameSite: 'Lax',
                    httpOnly: true,
                )
            );
        }

        if (($this->tokenAccessedInRequest || $this->pendingCookieEnvelope !== null)
            && !$response->hasHeader('Cache-Control')
        ) {
            $contentType = strtolower($response->getHeaderLine('Content-Type'));
            if ($contentType === '' || str_starts_with($contentType, 'text/html')) {
                $response = $response->withHeader('Cache-Control', 'private, no-cache');
            }
        }

        return $response;
    }

    private function unmaskAndVerify(string $existingNonce, string $submittedToken): bool
    {
        $unmasker = new MaskedCsrfToken(new class ($existingNonce) implements CsrfTokenInterface {
            public function __construct(private readonly string $nonce)
            {
            }

            public function getValue(): string
            {
                return $this->nonce;
            }

            public function validate(string $token): bool
            {
                return $token !== '' && hash_equals($this->nonce, $token);
            }
        });

        return $unmasker->validate($submittedToken);
    }

    private function parseVerifiedNonce(string $rawCookie): ?string
    {
        $parts = explode('.', $rawCookie);
        if (count($parts) !== 3 || !$this->isValidCookieTuple($parts[0], $parts[1], $parts[2])) {
            return null;
        }

        [$nonce, $issuedAtRaw, $mac] = $parts;
        $issuedAt = (int) $issuedAtRaw;
        $isMacValid = array_any(
            $this->resolveVerificationKeys(),
            fn(string $key): bool => hash_equals($this->computeMac($nonce, $issuedAt, $key), $mac)
        );

        return $isMacValid ? $nonce : null;
    }

    private function isValidCookieTuple(string $nonce, string $issuedAtRaw, string $mac): bool
    {
        $isWellFormed = preg_match(self::HEX_256_REGEX, $nonce) === 1
            && ctype_digit($issuedAtRaw)
            && preg_match(self::HEX_256_REGEX, $mac) === 1;
        if (!$isWellFormed) {
            return false;
        }

        $age = time() - (int) $issuedAtRaw;

        return $age >= -self::MAX_CLOCK_SKEW_SECONDS && $age <= $this->ttlSeconds;
    }

    private function computeMac(string $nonce, int $issuedAt, string $signingKey): string
    {
        return hash_hmac(
            'sha256',
            sprintf('%s|guest_csrf_v1|%s|%d', $this->tier->value, $nonce, $issuedAt),
            $signingKey
        );
    }

    private function resolvePrimarySigningKey(): string
    {
        $info = $this->hkdfInfo();
        if ($this->explicitSigningKey !== null && trim($this->explicitSigningKey) !== '') {
            return bin2hex(hash_hkdf('sha256', trim($this->explicitSigningKey), 32, $info));
        }

        try {
            return AppSecretKeyResolver::resolveDomainSigningKey($info);
        } catch (SystemConfigurationException) {
            self::$ephemeralFallbackKey ??= bin2hex(random_bytes(32));

            return bin2hex(hash_hkdf('sha256', self::$ephemeralFallbackKey, 32, $info));
        }
    }

    /** @return list<string> */
    private function resolveVerificationKeys(): array
    {
        $keys = [$this->resolvePrimarySigningKey()];
        if ($this->explicitSigningKey !== null) {
            return $keys;
        }

        $info = $this->hkdfInfo();
        foreach (AppSecretKeyResolver::resolvePreviousKeys() as $retiredMasterKey) {
            $keys[] = bin2hex(hash_hkdf('sha256', $retiredMasterKey, 32, $info));
        }

        return array_values(array_unique($keys));
    }

    private function hkdfInfo(): string
    {
        return 'csrf:guest-cookie:v1:' . $this->tier->value;
    }

    private function isCurrentRequestHttps(): bool
    {
        return $this->activeRequest !== null
            ? ClientIpResolver::isHttps($this->activeRequest)
            : ClientIpResolver::isServerHttps($_SERVER);
    }
}
