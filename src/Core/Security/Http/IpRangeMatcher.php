<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\NetworkUtilities\IpHelper;
use Yiisoft\NetworkUtilities\IpRanges;

/**
 * Matches IPv4/IPv6 addresses against exact addresses, network aliases, or CIDR ranges.
 *
 * Powered by `yiisoft/network-utilities` (`IpHelper`, `IpRanges`) with strict family isolation.
 * Used to evaluate trusted reverse proxy lists (rule AUTH-07, docs/standards/security-standard.md).
 *
 * @package App\Core\Security\Http
 */
final class IpRangeMatcher
{
    private const int BITS_PER_BYTE = 8;

    /**
     * Checks whether an IP address belongs to an exact address, network alias, or CIDR range.
     *
     * @param string $ip    Candidate IP address.
     * @param string $range Exact IP address, network alias (e.g. 'private', 'localhost'), or CIDR notation.
     * @return bool True when the address is inside the range.
     */
    public static function matches(string $ip, string $range): bool
    {
        $candidate = self::normalizeIpv4Mapped(trim($ip));
        $trimmedRange = trim($range);
        if (filter_var($candidate, FILTER_VALIDATE_IP) === false || $trimmedRange === '') {
            return false;
        }

        if (isset(IpRanges::DEFAULT_NETWORKS[$trimmedRange])) {
            return (new IpRanges([$trimmedRange]))->isAllowed($candidate);
        }

        $parts = explode('/', $trimmedRange, 2);
        $subnet = self::normalizeIpv4Mapped($parts[0]);
        $ipBinary = self::toBinary($candidate);
        $subnetBinary = self::toBinary($subnet);

        $comparable = $ipBinary !== null
            && $subnetBinary !== null
            && strlen($ipBinary) === strlen($subnetBinary);
        $maxBits = $comparable ? strlen((string) $ipBinary) * self::BITS_PER_BYTE : 0;
        $prefix = self::parsePrefix($parts[1] ?? null, $maxBits);

        return $comparable
            && $prefix !== null
            && IpHelper::inRange($candidate, $subnet . '/' . $prefix);
    }

    private static function normalizeIpv4Mapped(string $ip): string
    {
        if (preg_match('/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i', $ip, $m) === 1) {
            return filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? $m[1] : $ip;
        }

        return $ip;
    }

    /**
     * Evaluates an IP address against a list of ranges/aliases (supporting `!` negation via `IpRanges`).
     *
     * @param string       $ip     Candidate IP address.
     * @param list<string> $ranges List of CIDR ranges, exact IPs, or `IpRanges` network aliases.
     * @return bool True when allowed by the range set.
     */
    public static function matchesAny(string $ip, array $ranges): bool
    {
        $candidate = trim($ip);
        if (filter_var($candidate, FILTER_VALIDATE_IP) === false || $ranges === []) {
            return false;
        }

        $normalized = array_values(array_filter(
            array_map('trim', $ranges),
            static fn(string $r): bool => $r !== ''
        ));

        foreach ($normalized as $rule) {
            $rawRule = ltrim($rule, IpRanges::NEGATION_CHARACTER);
            $isNegated = str_starts_with($rule, IpRanges::NEGATION_CHARACTER);
            if (self::matches($candidate, $rawRule)) {
                return !$isNegated;
            }
        }

        return false;
    }

    /**
     * Converts a textual IP address into its packed binary form.
     */
    private static function toBinary(string $ip): ?string
    {
        $candidate = trim($ip);

        return filter_var($candidate, FILTER_VALIDATE_IP) === false ? null : (string) inet_pton($candidate);
    }

    /**
     * Parses the CIDR prefix length; a missing prefix means an exact address match.
     */
    private static function parsePrefix(?string $bits, int $maxBits): ?int
    {
        if ($bits === null) {
            return $maxBits;
        }

        $valid = ctype_digit($bits) && (int) $bits <= $maxBits;

        return $valid ? (int) $bits : null;
    }
}
