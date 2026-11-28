<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Http\SafeUriParser;
use Closure;
use InvalidArgumentException;

/**
 * Enterprise SSRF (Server-Side Request Forgery) Guard.
 *
 * Validates outgoing HTTP/UDP/cURL target endpoints against loopback, RFC 1918 private
 * subnets, RFC 6598 CGNAT, multicast, IPv6 link-local/site-local/ULA/mapped/NAT64/6to4/Teredo
 * ranges, cloud instance metadata services, and DNS rebinding (via CURLOPT_RESOLVE pinning).
 *
 * @package App\Core\Security\Http
 */
final readonly class SsrfGuard
{
    private const string ERR_REJECTED_URL = 'SSRF Protection rejected destination URL "%s". Destination is restricted.';
    private const string ERR_UNRESOLVED_HOST = 'SSRF Protection could not resolve destination host "%s".';
    private const string ERR_REJECTED_IP = 'SSRF Protection rejected resolved IP "%s" for host "%s".';
    private const array ALLOWED_SCHEMES = ['http', 'https'];

    /**
     * Checks if an individual IPv4 or IPv6 literal is a routable public IP address.
     */
    public static function isPublicIp(string $ip): bool
    {
        return IpAddressClassifier::isSingleIpSafe($ip, false);
    }

    /**
     * Resolves a hostname or IP literal and asserts every resolved address passes SSRF checks.
     *
     * @return string Primary validated IP address suitable for pinned socket connections.
     * @throws InvalidArgumentException When host is empty, unresolvable, or resolves to a restricted IP.
     */
    public static function resolveAndValidateHost(
        string $host,
        bool $allowPrivate = false,
        ?Closure $dnsResolver = null
    ): string {
        $clean = IpAddressClassifier::normalizeHost($host);
        if (
            $clean === ''
            || IpAddressClassifier::isCloudMetadataTarget($clean)
            || (!$allowPrivate && IpAddressClassifier::isLocalHostname($clean))
        ) {
            throw new InvalidArgumentException(sprintf(self::ERR_REJECTED_URL, $host));
        }

        $resolvedIps = self::resolveIps($clean, $dnsResolver);
        if ($resolvedIps === []) {
            if ($allowPrivate && IpAddressClassifier::isLocalHostname($clean)) {
                return '127.0.0.1';
            }
            throw new InvalidArgumentException(sprintf(self::ERR_UNRESOLVED_HOST, $clean));
        }

        self::assertAllResolvedIpsSafe($resolvedIps, $clean, $allowPrivate);

        return $resolvedIps[0];
    }

    /**
     * Checks if a target endpoint URL is safe from SSRF attacks.
     *
     * @param string       $url          Candidate endpoint URL.
     * @param bool         $allowPrivate Whether to permit RFC 1918 / loopback (for internal cluster communication).
     * @param Closure|null $dnsResolver  Optional deterministic DNS resolver `fn(string $host): list<string>`.
     */
    public static function isUrlSafe(string $url, bool $allowPrivate = false, ?Closure $dnsResolver = null): bool
    {
        $host = self::extractValidHost($url);
        if ($host === null || IpAddressClassifier::isCloudMetadataTarget($host)) {
            return false;
        }

        if (IpAddressClassifier::isLocalHostname($host) || IpAddressClassifier::isLoopbackOrUnspecified($host)) {
            return $allowPrivate;
        }

        return self::validateHostIps($host, $allowPrivate, $dnsResolver);
    }

    /**
     * Asserts that a target URL is safe, throwing an exception if unsafe.
     *
     * @throws InvalidArgumentException When URL violates SSRF safety rules.
     */
    public static function assertUrlSafe(string $url, bool $allowPrivate = false, ?Closure $dnsResolver = null): string
    {
        if (!self::isUrlSafe($url, $allowPrivate, $dnsResolver)) {
            throw new InvalidArgumentException(sprintf(self::ERR_REJECTED_URL, $url));
        }

        return $url;
    }

    /**
     * Validates URL safety and builds DNS-pinned cURL options to defeat DNS-rebinding TOCTOU attacks.
     *
     * @return array<int, mixed>
     * @throws InvalidArgumentException When URL violates SSRF safety rules.
     */
    public static function buildPinnedCurlOptions(
        string $url,
        bool $allowPrivate = false,
        ?Closure $dnsResolver = null
    ): array {
        $parsed = SafeUriParser::parse($url);
        $host = self::extractValidHost($url);
        if ($parsed === null || $host === null || IpAddressClassifier::isCloudMetadataTarget($host)) {
            throw new InvalidArgumentException(sprintf(self::ERR_REJECTED_URL, $url));
        }

        $port = $parsed->port ?? ($parsed->scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('SSRF Protection rejected invalid destination port.');
        }

        $options = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];

        $resolvedIps = self::resolveIps($host, $dnsResolver);
        if ($resolvedIps === []) {
            if ($allowPrivate && IpAddressClassifier::isLocalHostname($host)) {
                return $options;
            }
            throw new InvalidArgumentException(sprintf(self::ERR_UNRESOLVED_HOST, $host));
        }

        self::assertAllResolvedIpsSafe($resolvedIps, $host, $allowPrivate);
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            $pinnedIp = $resolvedIps[0];
            $formattedIp = str_contains($pinnedIp, ':') ? '[' . $pinnedIp . ']' : $pinnedIp;
            $options[CURLOPT_RESOLVE] = ["{$host}:{$port}:{$formattedIp}"];
        }

        return $options;
    }

    /**
     * Checks whether a hostname or IP literal targets cloud instance metadata endpoints.
     */
    public static function isCloudMetadataTarget(string $hostOrIp): bool
    {
        return IpAddressClassifier::isCloudMetadataTarget($hostOrIp);
    }

    /**
     * @param list<string> $resolvedIps
     */
    private static function assertAllResolvedIpsSafe(array $resolvedIps, string $host, bool $allowPrivate): void
    {
        foreach ($resolvedIps as $ip) {
            if (!IpAddressClassifier::isSingleIpSafe($ip, $allowPrivate)) {
                throw new InvalidArgumentException(sprintf(self::ERR_REJECTED_IP, $ip, $host));
            }
        }
    }

    private static function extractValidHost(string $url): ?string
    {
        $parsed = SafeUriParser::parse($url);
        if ($parsed === null || $parsed->scheme === null || $parsed->host === null) {
            return null;
        }

        $host = IpAddressClassifier::normalizeHost($parsed->host);

        return ($host !== '' && in_array($parsed->scheme, self::ALLOWED_SCHEMES, true)) ? $host : null;
    }

    private static function validateHostIps(string $host, bool $allowPrivate, ?Closure $dnsResolver = null): bool
    {
        $resolvedIps = self::resolveIps($host, $dnsResolver);
        if ($resolvedIps === []) {
            return false;
        }

        return array_all(
            $resolvedIps,
            static fn(string $ip): bool => IpAddressClassifier::isSingleIpSafe($ip, $allowPrivate)
        );
    }

    /** @return list<string> */
    private static function resolveIps(string $host, ?Closure $dnsResolver = null): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        return $dnsResolver !== null
            ? self::resolveCustomDnsIps($dnsResolver, $host)
            : self::resolveSystemDnsIps($host);
    }

    /** @return list<string> */
    private static function resolveCustomDnsIps(Closure $dnsResolver, string $host): array
    {
        /** @var array<int, mixed> $custom */
        $custom = ($dnsResolver)($host);
        $normalized = [];
        foreach ($custom as $entry) {
            $candidate = trim((string) $entry, IpAddressClassifier::HOST_TRIM_CHARS);
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                $normalized[] = $candidate;
            }
        }

        return array_values(array_unique($normalized));
    }

    /** @return list<string> */
    private static function resolveSystemDnsIps(string $host): array
    {
        $records = self::runQuietly(static fn(): array|false => dns_get_record($host, DNS_A | DNS_AAAA));
        $ips = is_array($records) ? self::extractDnsRecordIps($records) : [];
        if ($ips === []) {
            $fallback = self::runQuietly(static fn(): array|false => gethostbynamel($host));
            $ips = is_array($fallback) ? $fallback : [];
        }

        return array_values(array_unique($ips));
    }

    /**
     * Executes a native DNS lookup while capturing warnings cleanly without using `@`.
     *
     * @template T
     * @param Closure(): T $callback
     * @return T
     */
    private static function runQuietly(Closure $callback): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return $callback();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param array<int, mixed> $records
     * @return list<string>
     */
    private static function extractDnsRecordIps(array $records): array
    {
        $ips = [];
        foreach ($records as $rec) {
            if (!is_array($rec)) {
                continue;
            }
            foreach (['ip', 'ipv6'] as $field) {
                if (isset($rec[$field]) && is_string($rec[$field]) && $rec[$field] !== '') {
                    $ips[] = $rec[$field];
                }
            }
        }

        return $ips;
    }
}
