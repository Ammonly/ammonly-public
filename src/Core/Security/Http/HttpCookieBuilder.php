<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Centralized OWASP ASVS 5.0 / RFC 6265bis Host-Only Set-Cookie Builder.
 *
 * Guarantees trusted-proxy-aware `Secure` flag resolution via `ClientIpResolver::isHttps()`,
 * `__Host-` prefix invariants (`Secure`, `Path=/`, zero `Domain`), CRLF/header-injection
 * neutralization, and non-destructive `withAddedHeader('Set-Cookie', ...)` attachment.
 *
 * @package App\Core\Security\Http
 */
final readonly class HttpCookieBuilder
{
    private const string TOKEN_NAME_REGEX = '/\A[A-Za-z0-9!#$%&\'*+.^_`|~-]{1,128}\z/';
    private const string SAFE_PATH_REGEX = '/\A\/[^;\x00-\x1F\x7F]*\z/';

    /**
     * Resolves whether the incoming HTTP request arrived over HTTPS (honoring trusted TLS proxies).
     */
    public static function isSecureRequest(?ServerRequestInterface $request): bool
    {
        return $request !== null && ClientIpResolver::isHttps($request);
    }

    /**
     * Formats an RFC 6265bis Host-Only `Set-Cookie` header value.
     */
    public static function build(
        string $name,
        string $value,
        bool $secure = true,
        int $maxAge = 0,
        string $path = '/',
        string $sameSite = 'Lax',
        bool $httpOnly = false,
    ): string {
        $cleanName = self::assertValidCookieName($name);
        $isHostPrefixed = str_starts_with($cleanName, '__Host-');
        $effectivePath = $isHostPrefixed ? '/' : self::normalizePath($path);
        $effectiveSecure = $isHostPrefixed ? true : $secure;
        $normalizedSameSite = self::normalizeSameSite($sameSite);
        if ($normalizedSameSite === 'None') {
            $effectiveSecure = true;
        }

        $parts = [
            sprintf('%s=%s', $cleanName, rawurlencode($value)),
            'Path=' . $effectivePath,
        ];
        if ($maxAge > 0) {
            $parts[] = 'Max-Age=' . $maxAge;
        }
        $parts[] = 'SameSite=' . $normalizedSameSite;
        if ($effectiveSecure) {
            $parts[] = 'Secure';
        }
        if ($httpOnly) {
            $parts[] = 'HttpOnly';
        }

        return implode('; ', $parts);
    }

    /**
     * Formats an immediate Host-Only cookie expiration header (`Max-Age=0`).
     */
    public static function expire(
        string $name,
        bool $secure = true,
        string $path = '/',
        string $sameSite = 'Lax',
        bool $httpOnly = false,
    ): string {
        $cleanName = self::assertValidCookieName($name);
        $isHostPrefixed = str_starts_with($cleanName, '__Host-');
        $effectivePath = $isHostPrefixed ? '/' : self::normalizePath($path);
        $effectiveSecure = $isHostPrefixed ? true : $secure;
        $normalizedSameSite = self::normalizeSameSite($sameSite);
        if ($normalizedSameSite === 'None') {
            $effectiveSecure = true;
        }

        $parts = [
            $cleanName . '=',
            'Path=' . $effectivePath,
            'Max-Age=0',
            'Expires=Thu, 01 Jan 1970 00:00:00 GMT',
            'SameSite=' . $normalizedSameSite,
        ];
        if ($effectiveSecure) {
            $parts[] = 'Secure';
        }
        if ($httpOnly) {
            $parts[] = 'HttpOnly';
        }

        return implode('; ', $parts);
    }

    /**
     * Appends a `Set-Cookie` header to a PSR-7 response without clobbering existing cookies.
     */
    public static function appendToResponse(
        ResponseInterface $response,
        string $name,
        string $value,
        ?ServerRequestInterface $request = null,
        int $maxAge = 0,
        string $sameSite = 'Lax',
        bool $httpOnly = false,
    ): ResponseInterface {
        return $response->withAddedHeader(
            'Set-Cookie',
            self::build($name, $value, self::isSecureRequest($request), $maxAge, '/', $sameSite, $httpOnly)
        );
    }

    private static function assertValidCookieName(string $name): string
    {
        $trimmed = trim($name);
        if (preg_match(self::TOKEN_NAME_REGEX, $trimmed) !== 1) {
            throw new InvalidArgumentException('Invalid RFC 6265 cookie token name.');
        }

        return $trimmed;
    }

    private static function normalizePath(string $path): string
    {
        $trimmed = trim($path);
        if ($trimmed === '' || preg_match(self::SAFE_PATH_REGEX, $trimmed) !== 1) {
            return '/';
        }

        return $trimmed;
    }

    private static function normalizeSameSite(string $sameSite): string
    {
        return match (strtolower(trim($sameSite))) {
            'strict' => 'Strict',
            'none'   => 'None',
            default  => 'Lax',
        };
    }
}
