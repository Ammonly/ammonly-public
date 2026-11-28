<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure IPv4/IPv6 exact and CIDR subnet matcher for API account network allowlists (ASVS 5.0 V8.1.3).
 */
final readonly class IpCidrMatcher
{
    /**
     * @param list<string> $allowedPatterns
     */
    public static function matchesAny(string $clientIp, array $allowedPatterns): bool
    {
        $packedIp = self::packValidIp(trim($clientIp));
        if ($packedIp === null) {
            return false;
        }

        foreach ($allowedPatterns as $pattern) {
            if (self::matchesSingle($packedIp, trim($pattern))) {
                return true;
            }
        }

        return false;
    }

    private static function matchesSingle(string $packedIp, string $pattern): bool
    {
        if ($pattern === '') {
            return false;
        }
        if ($pattern === '*') {
            return true;
        }

        return str_contains($pattern, '/')
            ? self::matchesCidr($packedIp, $pattern)
            : self::matchesExact($packedIp, $pattern);
    }

    private static function matchesExact(string $packedIp, string $pattern): bool
    {
        $packedRule = self::packValidIp($pattern);

        return $packedRule !== null && hash_equals($packedRule, $packedIp);
    }

    private static function matchesCidr(string $packedIp, string $pattern): bool
    {
        [$subnet, $bitsRaw] = explode('/', $pattern, 2);
        $packedSubnet = self::packValidIp(trim($subnet));
        $trimmedBits = trim($bitsRaw);
        $maxBits = strlen($packedIp) * 8;

        if ($packedSubnet === null || strlen($packedSubnet) !== strlen($packedIp) || !ctype_digit($trimmedBits)) {
            return false;
        }

        $bits = (int) $trimmedBits;

        return $bits >= 0 && $bits <= $maxBits && self::comparePrefixBits($packedIp, $packedSubnet, $bits);
    }

    private static function comparePrefixBits(string $packedIp, string $packedSubnet, int $bits): bool
    {
        $fullBytes = intdiv($bits, 8);
        $remBits = $bits % 8;

        if ($fullBytes > 0 && substr($packedIp, 0, $fullBytes) !== substr($packedSubnet, 0, $fullBytes)) {
            return false;
        }
        if ($remBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remBits)) & 0xFF;

        return (ord($packedIp[$fullBytes]) & $mask) === (ord($packedSubnet[$fullBytes]) & $mask);
    }

    private static function packValidIp(string $ip): ?string
    {
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $packed = inet_pton($ip);

        return $packed !== false ? $packed : null;
    }
}
