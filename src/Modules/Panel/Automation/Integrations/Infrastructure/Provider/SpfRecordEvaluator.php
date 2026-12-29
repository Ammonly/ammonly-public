<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Infrastructure\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Closure;

/**
 * Recursive RFC 7208 SPF Record Evaluator (`ip4:`, `ip6:`, `a`, `mx`, `include:`, `redirect=`)
 * enforcing the mandatory 10-DNS-lookup ceiling against DNS amplification DoS.
 */
final readonly class SpfRecordEvaluator
{
    private const int MAX_SPF_DNS_LOOKUPS = 10;

    /**
     * @param Closure(string, string): (string|null) $txtRecordLookup
     * @param Closure(string): list<string>|null     $dnsHostIpResolver
     */
    public function __construct(
        private Closure $txtRecordLookup,
        private ?Closure $dnsHostIpResolver = null,
    ) {
    }

    public function evaluate(?string $spfRecord, ?string $senderIp, string $domain = ''): string
    {
        if ($spfRecord === null || $senderIp === null || filter_var($senderIp, FILTER_VALIDATE_IP) === false) {
            return 'unverified';
        }

        $dnsLookups = 0;
        $visited = $domain !== '' ? [$domain => true] : [];

        return $this->evaluateRecursive($spfRecord, $senderIp, $domain, $dnsLookups, $visited) ?? 'unverified';
    }

    /** @param array<string, bool> $visited */
    private function evaluateRecursive(
        string $spfRecord,
        string $senderIp,
        string $currentDomain,
        int &$dnsLookups,
        array &$visited
    ): ?string {
        $tokens = preg_split('/\s+/', strtolower(trim($spfRecord))) ?: [];
        $redirectTarget = null;

        foreach ($tokens as $token) {
            if ($token === '' || $token === 'v=spf1') {
                continue;
            }
            if (str_starts_with($token, 'redirect=')) {
                $redirectTarget = substr($token, 9);
                continue;
            }
            $matched = $this->matchMechanism($token, $senderIp, $currentDomain, $dnsLookups, $visited);
            $verdict = $dnsLookups > self::MAX_SPF_DNS_LOOKUPS ? 'unverified' : $matched;
            if ($verdict !== null) {
                return $verdict;
            }
        }

        if ($redirectTarget !== null && $redirectTarget !== '' && !isset($visited[$redirectTarget])) {
            return $this->evaluateNestedDomain($redirectTarget, $senderIp, $dnsLookups, $visited);
        }

        return $dnsLookups > self::MAX_SPF_DNS_LOOKUPS ? 'unverified' : null;
    }

    /** @param array<string, bool> $visited */
    private function matchMechanism(
        string $rawToken,
        string $senderIp,
        string $currentDomain,
        int &$dnsLookups,
        array &$visited
    ): ?string {
        [$qualifier, $mechanism] = $this->splitQualifierAndMechanism($rawToken);
        $verdict = $this->resolveQualifierVerdict($qualifier);

        if ($mechanism === 'all') {
            return $verdict;
        }
        if (str_starts_with($mechanism, 'include:')) {
            return $this->matchIncludeMechanism(substr($mechanism, 8), $verdict, $senderIp, $dnsLookups, $visited);
        }

        $didMatch = $this->doesMechanismMatchIp($mechanism, $senderIp, $currentDomain, $dnsLookups);

        return $didMatch ? $verdict : null;
    }

    /** @return array{0: string, 1: string} */
    private function splitQualifierAndMechanism(string $rawToken): array
    {
        if (in_array($rawToken[0], ['+', '-', '~', '?'], true)) {
            return [$rawToken[0], substr($rawToken, 1)];
        }

        return ['+', $rawToken];
    }

    private function resolveQualifierVerdict(string $qualifier): string
    {
        return match ($qualifier) {
            '-'     => 'fail',
            '~'     => 'softfail',
            '?'     => 'neutral',
            default => 'pass',
        };
    }

    /** @param array<string, bool> $visited */
    private function matchIncludeMechanism(
        string $incDomain,
        ?string $verdict,
        string $senderIp,
        int &$dnsLookups,
        array &$visited
    ): ?string {
        if ($incDomain === '' || isset($visited[$incDomain])) {
            return null;
        }
        $nested = $this->evaluateNestedDomain($incDomain, $senderIp, $dnsLookups, $visited);

        return $nested === 'pass' ? $verdict : null;
    }

    private function doesMechanismMatchIp(
        string $mechanism,
        string $senderIp,
        string $currentDomain,
        int &$dnsLookups
    ): bool {
        if (str_starts_with($mechanism, 'ip4:')) {
            return $this->ipv4MatchesCidr($senderIp, substr($mechanism, 4));
        }
        if (str_starts_with($mechanism, 'ip6:')) {
            return $this->ipv6MatchesCidr($senderIp, substr($mechanism, 4));
        }
        $isHost = $mechanism === 'a' || str_starts_with($mechanism, 'a:')
            || $mechanism === 'mx' || str_starts_with($mechanism, 'mx:');

        return $isHost && $this->matchHostMechanism($mechanism, $currentDomain, $senderIp, $dnsLookups);
    }

    /** @param array<string, bool> $visited */
    private function evaluateNestedDomain(
        string $targetDomain,
        string $senderIp,
        int &$dnsLookups,
        array &$visited
    ): ?string {
        $dnsLookups++;
        if ($dnsLookups > self::MAX_SPF_DNS_LOOKUPS) {
            return null;
        }
        $visited[$targetDomain] = true;
        $nestedTxt = ($this->txtRecordLookup)($targetDomain, 'v=spf1');

        return $nestedTxt !== null
            ? $this->evaluateRecursive($nestedTxt, $senderIp, $targetDomain, $dnsLookups, $visited)
            : null;
    }

    private function matchHostMechanism(
        string $mechanism,
        string $currentDomain,
        string $senderIp,
        int &$dnsLookups
    ): bool {
        $dnsLookups++;
        $parts = explode(':', $mechanism, 2);
        $targetHost = ($parts[1] ?? '') !== '' ? $parts[1] : $currentDomain;
        if ($dnsLookups > self::MAX_SPF_DNS_LOOKUPS || $targetHost === '') {
            return false;
        }

        $ips = $this->dnsHostIpResolver !== null
            ? ($this->dnsHostIpResolver)($parts[0] . ':' . $targetHost)
            : $this->resolveSystemHostIps($targetHost, $parts[0] === 'mx');

        return in_array($senderIp, $ips, true);
    }

    /** @return list<string> */
    private function resolveSystemHostIps(string $host, bool $viaMx): array
    {
        set_error_handler(static fn(): bool => true);
        try {
            $hosts = $viaMx ? $this->resolveMxTargetHosts($host) : [$host];
            $ips = [];
            foreach ($hosts as $h) {
                $ips = array_merge($ips, $this->queryHostAddressIps($h));
            }
            return $ips;
        } finally {
            restore_error_handler();
        }
    }

    /** @return list<string> */
    private function resolveMxTargetHosts(string $host): array
    {
        $mxRecords = dns_get_record($host, DNS_MX);
        if (!is_array($mxRecords)) {
            return [];
        }
        $hosts = [];
        foreach (array_slice($mxRecords, 0, 4) as $mx) {
            if (is_string($mx['target'] ?? null) && $mx['target'] !== '') {
                $hosts[] = $mx['target'];
            }
        }

        return $hosts;
    }

    /** @return list<string> */
    private function queryHostAddressIps(string $host): array
    {
        $recs = dns_get_record($host, DNS_A | DNS_AAAA);
        if (!is_array($recs)) {
            return [];
        }
        $ips = [];
        foreach ($recs as $r) {
            $ip = $r['ip'] ?? $r['ipv6'] ?? null;
            if (is_string($ip) && $ip !== '') {
                $ips[] = $ip;
            }
        }

        return $ips;
    }

    private function ipv4MatchesCidr(string $ip, string $cidr): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }
        $subnet = $cidr;
        $maskBits = 32;
        if (str_contains($cidr, '/')) {
            [$subnet, $bits] = explode('/', $cidr, 2);
            $maskBits = (int) $bits;
        }
        $ipLong = ip2long($ip);
        $subLong = ip2long($subnet);
        if ($ipLong === false || $subLong === false || $maskBits < 0 || $maskBits > 32) {
            return false;
        }
        $mask = $maskBits === 0 ? 0 : (~0 << (32 - $maskBits));

        return ($ipLong & $mask) === ($subLong & $mask);
    }

    private function ipv6MatchesCidr(string $ip, string $cidr): bool
    {
        $subnet = $cidr;
        $prefixLen = 128;
        if (str_contains($cidr, '/')) {
            [$subnet, $rawLen] = explode('/', $cidr, 2);
            $prefixLen = (int) $rawLen;
        }
        $ipBin = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? inet_pton($ip) : false;
        $subBin = ($prefixLen >= 0 && $prefixLen <= 128) ? inet_pton($subnet) : false;
        if ($ipBin === false || $subBin === false) {
            return false;
        }

        $fullBytes = intdiv($prefixLen, 8);
        $remBits = $prefixLen % 8;
        $prefixMatches = $fullBytes === 0 || substr($ipBin, 0, $fullBytes) === substr($subBin, 0, $fullBytes);
        if (!$prefixMatches || $remBits === 0) {
            return $prefixMatches;
        }

        $mask = (0xFF << (8 - $remBits)) & 0xFF;

        return (ord($ipBin[$fullBytes]) & $mask) === (ord($subBin[$fullBytes]) & $mask);
    }
}
