<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Closure;
use NoDiscard;

/**
 * Hardened RFC 3986 URI parser leveraging PHP 8.5's native Uri\Rfc3986\Uri extension
 * with deterministic RFC 3986 pre-validation fallback on PHP 8.4 runtimes.
 *
 * Eliminates URL parser confusion vectors (control bytes, unencoded whitespace,
 * backslash authority/path confusion, and multi-@ userinfo spoofing).
 *
 * @package App\Shared\Http
 */
final readonly class SafeUriParser
{
    private const string NATIVE_URI_CLASS = 'Uri\\Rfc3986\\Uri';

    /**
     * Parses a candidate URI into an immutable ParsedUri value object or null when invalid.
     *
     * @param string $rawUri Candidate absolute or relative URI string.
     * @param (callable(string): ?object)|null $rfc3986Adapter Optional native/test RFC 3986 parser adapter.
     */
    #[NoDiscard]
    public static function parse(string $rawUri, ?callable $rfc3986Adapter = null): ?ParsedUri
    {
        $sanitized = self::preValidateRfc3986($rawUri);
        if ($sanitized === null) {
            return null;
        }

        $adapter = $rfc3986Adapter ?? (class_exists(self::NATIVE_URI_CLASS) ? [self::NATIVE_URI_CLASS, 'parse'] : null);
        if ($adapter !== null) {
            $encoded = self::encodeNonAsciiCharacters($sanitized);
            return self::hydrateFromNativeUri(Closure::fromCallable($adapter)($encoded));
        }

        return self::parseValidatedFallback($sanitized);
    }

    /**
     * Executes deterministic RFC 3986 pre-validated parsing via the fallback engine.
     */
    #[NoDiscard]
    public static function parseFallback(string $rawUri): ?ParsedUri
    {
        $sanitized = self::preValidateRfc3986($rawUri);

        return $sanitized !== null ? self::parseValidatedFallback($sanitized) : null;
    }

    /**
     * Parses a URI into a normalized associative component map or null when invalid.
     *
     * @return array{
     *     scheme?: string,
     *     host?: string,
     *     port?: int,
     *     user?: string,
     *     pass?: string,
     *     path?: string,
     *     query?: string,
     *     fragment?: string
     * }|null
     */
    #[NoDiscard]
    public static function parseComponents(string $rawUri): ?array
    {
        return self::parse($rawUri)?->toComponents();
    }

    /**
     * Extracts normalized URI path component or returns the provided default fallback.
     */
    #[NoDiscard]
    public static function extractPath(string $rawUri, string $default = '/'): string
    {
        $path = self::parse($rawUri)?->path;

        return ($path !== null && $path !== '') ? $path : $default;
    }

    /**
     * Extracts normalized lowercase hostname (unbracketed for IPv6) or null when absent/invalid.
     */
    #[NoDiscard]
    public static function extractHost(string $rawUri): ?string
    {
        return self::parse($rawUri)?->host;
    }

    /**
     * Extracts raw query string component (without leading '?') or null when absent/invalid.
     */
    #[NoDiscard]
    public static function extractQuery(string $rawUri): ?string
    {
        $query = self::parse($rawUri)?->query;

        return ($query !== null && $query !== '') ? $query : null;
    }

    /**
     * Enforces RFC 3986 structural invariants before delegating to the underlying parser.
     */
    private static function preValidateRfc3986(string $rawUri): ?string
    {
        $trimmed = trim($rawUri);
        if (
            $trimmed === ''
            || preg_match('//u', $trimmed) !== 1
            || preg_match('/[\x00-\x20\x7F]/', $trimmed) === 1
        ) {
            return null;
        }

        $hierarchicalPart = substr($trimmed, 0, strcspn($trimmed, '?#'));
        if (str_contains($hierarchicalPart, '\\') || self::hasMalformedAuthority($hierarchicalPart)) {
            return null;
        }

        return $trimmed;
    }

    /**
     * Rejects multi-@ userinfo confusion, invalid scheme prefixes, and malformed host:port pairs.
     */
    private static function hasMalformedAuthority(string $hierarchicalPart): bool
    {
        if (!str_contains($hierarchicalPart, '//')) {
            return false;
        }

        [$schemePrefix, $rest] = explode('//', $hierarchicalPart, 2);
        $validScheme = $schemePrefix === '' || preg_match('/^[a-zA-Z][a-zA-Z0-9+\-.]*:$/', $schemePrefix) === 1;
        $authority = explode('/', $rest, 2)[0];

        if (!$validScheme || $authority === '' || substr_count($authority, '@') > 1) {
            return true;
        }

        $hostPort = str_contains($authority, '@') ? explode('@', $authority, 2)[1] : $authority;

        return !self::isValidHostPort($hostPort);
    }

    /**
     * Validates host:port syntax including bracketed IPv6 literals and TCP port bounds (1..65535).
     */
    private static function isValidHostPort(string $hostPort): bool
    {
        if ($hostPort === '') {
            return false;
        }

        if (str_starts_with($hostPort, '[')) {
            $closingPos = strpos($hostPort, ']');
            $portPart = $closingPos !== false ? substr($hostPort, $closingPos + 1) : ':invalid';
            return $closingPos !== false && $closingPos > 1 && ($portPart === '' || self::isValidPortSuffix($portPart));
        }

        $hasInvalidDelimiters = str_contains($hostPort, ']') || substr_count($hostPort, ':') > 1;
        [$hostOnly, $portNum] = str_contains($hostPort, ':') ? explode(':', $hostPort, 2) : [$hostPort, null];

        return !$hasInvalidDelimiters
            && $hostOnly !== ''
            && ($portNum === null || self::isValidPortSuffix(':' . $portNum));
    }

    private static function isValidPortSuffix(string $portSuffix): bool
    {
        if (preg_match('/^:(\d{1,5})$/', $portSuffix, $matches) !== 1) {
            return false;
        }

        $port = (int) $matches[1];

        return $port >= 1 && $port <= 65535;
    }

    private static function encodeNonAsciiCharacters(string $uri): string
    {
        return (string) preg_replace_callback(
            '/[\x80-\xFF]+/',
            static fn(array $matches): string => rawurlencode($matches[0]),
            $uri
        );
    }

    private static function hydrateFromNativeUri(?object $nativeUri): ?ParsedUri
    {
        if ($nativeUri === null) {
            return null;
        }

        /** @var string|null $rawPath */
        $rawPath = method_exists($nativeUri, 'getPath') ? $nativeUri->getPath() : null;
        $normalizedPath = is_string($rawPath) && $rawPath !== '' ? $rawPath : null;

        return new ParsedUri(
            scheme: method_exists($nativeUri, 'getScheme') ? $nativeUri->getScheme() : null,
            host: method_exists($nativeUri, 'getHost') ? $nativeUri->getHost() : null,
            port: method_exists($nativeUri, 'getPort') ? $nativeUri->getPort() : null,
            path: $normalizedPath,
            query: method_exists($nativeUri, 'getQuery') ? $nativeUri->getQuery() : null,
            fragment: method_exists($nativeUri, 'getFragment') ? $nativeUri->getFragment() : null,
            user: method_exists($nativeUri, 'getUsername') ? $nativeUri->getUsername() : null,
            pass: method_exists($nativeUri, 'getPassword') ? $nativeUri->getPassword() : null,
        );
    }

    private static function parseValidatedFallback(string $sanitized): ?ParsedUri
    {
        $isOriginRelativePath = str_starts_with($sanitized, '/') && !str_starts_with($sanitized, '//');
        $parts = parse_url($isOriginRelativePath ? 'https://rfc3986.local' . $sanitized : $sanitized);
        if (!is_array($parts)) {
            return null;
        }

        return new ParsedUri(
            scheme: $isOriginRelativePath ? null : ($parts['scheme'] ?? null),
            host: $isOriginRelativePath ? null : ($parts['host'] ?? null),
            port: $isOriginRelativePath || !isset($parts['port']) ? null : (int) $parts['port'],
            path: isset($parts['path']) && $parts['path'] !== '' ? $parts['path'] : null,
            query: $parts['query'] ?? null,
            fragment: $parts['fragment'] ?? null,
            user: $isOriginRelativePath ? null : ($parts['user'] ?? null),
            pass: $isOriginRelativePath ? null : ($parts['pass'] ?? null),
        );
    }
}
