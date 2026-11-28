<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Classifies IPv4 and IPv6 addresses against private, loopback, CGNAT, multicast,
 * site-local, special-purpose, transition-embedded, and cloud metadata ranges.
 *
 * @package App\Core\Security\Http
 */
final readonly class IpAddressClassifier
{
    public const string HOST_TRIM_CHARS = " \t\n\r\0\x0B[].";

    private const array METADATA_HOSTNAMES = [
        'metadata.google.internal',
        'instance-data',
        'metadata.azure.internal',
    ];

    private const array LOCAL_HOSTNAMES = [
        'localhost',
        'localhost.localdomain',
    ];

    /** @var list<string> Cloud metadata IP literals that are never allowed even when private ranges are permitted. */
    private const array ALWAYS_BLOCKED_IPS = [
        '169.254.169.254',
        '169.254.170.2',
        '100.100.100.200',
        'fd00:ec2::254',
    ];

    /** @var list<string> Non-routable loopback/unspecified literals. */
    private const array PRIVATE_LOOPBACK_IPS = [
        '127.0.0.1',
        '0.0.0.0',
        '::1',
        '::',
    ];

    /**
     * Special IPv4 ranges not filtered by PHP FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE:
     * RFC 6598 CGNAT (100.64.0.0/10), RFC 6890 IETF (192.0.0.0/24),
     * RFC 2544 benchmarking (198.18.0.0/15), and IPv4 multicast (224.0.0.0/4).
     *
     * @var list<string>
     */
    private const array NON_PUBLIC_IPV4_CIDRS = [
        '100.64.0.0/10',
        '192.0.0.0/24',
        '198.18.0.0/15',
        '224.0.0.0/4',
    ];

    public static function normalizeHost(string $hostOrIp): string
    {
        return strtolower(trim($hostOrIp, self::HOST_TRIM_CHARS));
    }

    public static function isLocalHostname(string $host): bool
    {
        $clean = self::normalizeHost($host);

        return in_array($clean, self::LOCAL_HOSTNAMES, true)
            || str_ends_with($clean, '.local')
            || str_ends_with($clean, '.localhost');
    }

    public static function isLoopbackOrUnspecified(string $ip): bool
    {
        return in_array(self::normalizeHost($ip), self::PRIVATE_LOOPBACK_IPS, true);
    }

    /**
     * Checks whether a hostname or IP literal targets cloud instance metadata endpoints.
     */
    public static function isCloudMetadataTarget(string $hostOrIp): bool
    {
        $clean = self::normalizeHost($hostOrIp);
        if (in_array($clean, self::METADATA_HOSTNAMES, true) || in_array($clean, self::ALWAYS_BLOCKED_IPS, true)) {
            return true;
        }

        $embeddedIpv4 = self::extractEmbeddedIpv4($clean);

        return $embeddedIpv4 !== null && in_array($embeddedIpv4, self::ALWAYS_BLOCKED_IPS, true);
    }

    /**
     * Evaluates whether a single IPv4 or IPv6 literal is permitted under the given private-range policy.
     */
    public static function isSingleIpSafe(string $ip, bool $allowPrivate): bool
    {
        $clean = self::normalizeHost($ip);
        if (filter_var($clean, FILTER_VALIDATE_IP) === false || self::isCloudMetadataTarget($clean)) {
            return false;
        }

        $ipv4Target = filter_var($clean, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            ? $clean
            : self::extractEmbeddedIpv4($clean);
        if ($ipv4Target !== null) {
            return self::isPublicIpv4($ipv4Target, $allowPrivate);
        }

        return $allowPrivate || (
            !in_array($clean, self::PRIVATE_LOOPBACK_IPS, true)
            && !self::isNonPublicIpv6($clean)
            && filter_var($clean, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
        );
    }

    public static function isPublicIpv4(string $ipv4, bool $allowPrivate): bool
    {
        if (self::isCloudMetadataTarget($ipv4)) {
            return false;
        }

        if ($allowPrivate) {
            return true;
        }

        $flags = FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;

        return !in_array($ipv4, self::PRIVATE_LOOPBACK_IPS, true)
            && filter_var($ipv4, FILTER_VALIDATE_IP, $flags) !== false
            && !IpRangeMatcher::matchesAny($ipv4, self::NON_PUBLIC_IPV4_CIDRS);
    }

    public static function isNonPublicIpv6(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return false;
        }

        $packed = inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return true;
        }

        $b0 = ord($packed[0]);
        $b1 = ord($packed[1]);
        $isLoopbackOrUnspec = $packed === str_repeat("\x00", 16) || $packed === (str_repeat("\x00", 15) . "\x01");
        $isLinkOrSiteLocal = $b0 === 0xfe && (($b1 & 0xc0) === 0x80 || ($b1 & 0xc0) === 0xc0);
        $isUlaOrMulticast = ($b0 & 0xfe) === 0xfc || $b0 === 0xff;
        $isSpecialPurpose = str_starts_with($packed, "\x20\x01\x0d\xb8")
            || str_starts_with($packed, "\x20\x01\x00\x02\x00\x00")
            || str_starts_with($packed, "\x01\x00\x00\x00\x00\x00\x00\x00");

        return $isLoopbackOrUnspec || $isLinkOrSiteLocal || $isUlaOrMulticast || $isSpecialPurpose;
    }

    /**
     * Extracts embedded 4-byte IPv4 from IPv4-mapped (`::ffff:0:0/96`), IPv4-compatible (`::/96`),
     * NAT64 (`64:ff9b::/96`, `64:ff9b:1::/48`), 6to4 (`2002::/16`), and Teredo (`2001:0000::/32`) addresses.
     */
    public static function extractEmbeddedIpv4(string $ip): ?string
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? inet_pton($ip) : false;
        $rawV4 = (is_string($packed) && strlen($packed) === 16)
            ? self::extractPackedTransitionIpv4($packed)
            : null;
        if ($rawV4 === null || strlen($rawV4) !== 4) {
            return null;
        }

        $v4 = inet_ntop($rawV4);

        return is_string($v4) ? $v4 : null;
    }

    private static function extractPackedTransitionIpv4(string $packed): ?string
    {
        $prefix12 = substr($packed, 0, 12);
        $tail4 = substr($packed, 12, 4);
        $isTailTransition = $prefix12 === (str_repeat("\x00", 10) . "\xff\xff")
            || $prefix12 === ("\x00\x64\xff\x9b" . str_repeat("\x00", 8))
            || str_starts_with($packed, "\x00\x64\xff\x9b\x00\x01")
            || ($prefix12 === str_repeat("\x00", 12) && $tail4 !== "\x00\x00\x00\x00" && $tail4 !== "\x00\x00\x00\x01");

        return match (true) {
            $isTailTransition => $tail4,
            str_starts_with($packed, "\x20\x02") => substr($packed, 2, 4),
            str_starts_with($packed, "\x20\x01\x00\x00") => ~$tail4,
            default => null,
        };
    }
}
