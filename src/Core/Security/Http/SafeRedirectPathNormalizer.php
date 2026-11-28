<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Http\SafeUriParser;
use App\Shared\Infrastructure\Security\TrustedDomainService;

/**
 * Open Redirect and HTTP Response Splitting Immunity Guard (OWASP ASVS V5.1).
 *
 * Validates and normalizes relative paths used in HTTP 30x Location redirect headers.
 * Rejects external schemes, protocol-relative URIs (//), backslash evasions (/\, \\),
 * CRLF characters (\r, \n), and URL-encoded bypass variants.
 *
 * @package App\Core\Security\Http
 */
final readonly class SafeRedirectPathNormalizer
{
    private const string DEFAULT_FALLBACK = '/dashboard';

    /**
     * Normalizes a candidate redirect target, permitting internal paths and trusted domains.
     *
     * @param string|null               $candidate      Candidate redirect target.
     * @param TrustedDomainService|null $trustedDomains Optional domain whitelist guard.
     * @param string                    $fallback       Fallback target if candidate is invalid.
     * @return string Safe validated redirect target.
     */
    public static function normalizeUrl(
        ?string $candidate,
        ?TrustedDomainService $trustedDomains = null,
        string $fallback = self::DEFAULT_FALLBACK
    ): string {
        $clean = $candidate !== null ? trim(str_replace(["\0", "\r", "\n"], '', $candidate)) : '';
        if ($clean === '' || $clean === '/') {
            return $fallback;
        }
        if (str_starts_with($clean, '/')) {
            return self::normalize($clean, $fallback);
        }

        $parsed = SafeUriParser::parse($clean);
        $isTrustedExternal = $parsed !== null
            && $parsed->scheme !== null
            && $parsed->host !== null
            && in_array($parsed->scheme, ['http', 'https'], true)
            && $trustedDomains !== null
            && $trustedDomains->isHostTrusted($parsed->host);

        return $isTrustedExternal ? $clean : $fallback;
    }


    /**
     * Normalizes a redirect target path, returning a safe internal path or the fallback.
     *
     * @param string $path     Candidate redirect path or URI.
     * @param string $fallback Safe default path returned when candidate is invalid or unsafe.
     * @return string Validated internal path guaranteed to begin with single '/' and no host.
     */
    public static function normalize(string $path, string $fallback = self::DEFAULT_FALLBACK): string
    {
        $candidate = trim($path);
        if ($candidate === '' || !self::isSafe($candidate)) {
            return $fallback;
        }

        if ($candidate === '/') {
            return $fallback;
        }

        return $candidate;
    }

    /**
     * Evaluates whether a redirect path is strictly safe against open redirect and splitting attacks.
     *
     * @param string $path Candidate path to evaluate.
     * @return bool True if candidate path is internal and safe.
     */
    public static function isSafe(string $path): bool
    {
        if ($path === '' || self::hasDangerousCharsOrScheme($path)) {
            return false;
        }

        if (!str_starts_with($path, '/') || str_starts_with($path, '//') || str_contains($path, '\\')) {
            return false;
        }

        $decoded = rawurldecode($path);
        return $decoded === $path || self::isSafeDecodedPath($decoded);
    }

    private static function hasDangerousCharsOrScheme(string $str): bool
    {
        return preg_match('/[\x00-\x1f\x7f]/', $str) === 1
            || preg_match('#^[a-zA-Z][a-zA-Z0-9+\-.]*:#', $str) === 1;
    }

    private static function isSafeDecodedPath(string $decoded): bool
    {
        return !self::hasDangerousCharsOrScheme($decoded)
            && str_starts_with($decoded, '/')
            && !str_starts_with($decoded, '//')
            && !str_contains($decoded, '\\');
    }

    /**
     * Normalizes an HTTP Referer header, ensuring it points to the same host or safe internal path.
     *
     * @param string|null $referer     HTTP Referer header value.
     * @param string|null $currentHost Current request host.
     * @param string      $fallback    Safe fallback path.
     * @return string Safe internal redirect path.
     */
    public static function normalizeReferer(
        ?string $referer,
        ?string $currentHost = null,
        string $fallback = self::DEFAULT_FALLBACK
    ): string {
        $clean = self::cleanRefererString($referer);
        if ($clean === null) {
            return $fallback;
        }

        if (str_starts_with($clean, '/')) {
            return self::normalize($clean, $fallback);
        }

        return self::resolveExternalReferer($clean, $currentHost, $fallback);
    }

    private static function cleanRefererString(?string $referer): ?string
    {
        if ($referer === null) {
            return null;
        }
        $clean = trim(str_replace(["\0", "\r", "\n"], '', $referer));
        return $clean !== '' ? $clean : null;
    }

    private static function resolveExternalReferer(string $clean, ?string $currentHost, string $fallback): string
    {
        $parsed = SafeUriParser::parse($clean);
        if ($parsed === null || $parsed->host === null) {
            return $fallback;
        }

        if ($currentHost !== null && $currentHost !== '') {
            $targetHost = strtolower(explode(':', $currentHost)[0]);
            if ($parsed->host !== $targetHost) {
                return $fallback;
            }
        }

        $path = $parsed->path ?? '/';
        $query = '';
        if ($parsed->query !== null && $parsed->query !== '') {
            $query = '?' . $parsed->query;
        }

        return self::normalize($path . $query, $fallback);
    }
}

