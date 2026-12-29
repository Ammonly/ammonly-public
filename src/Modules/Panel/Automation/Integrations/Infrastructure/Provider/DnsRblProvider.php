<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Infrastructure\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Integrations\Domain\Contract\SecurityCheckResult;
use Closure;

/**
 * DNS-based Real-time Blackhole List (RBL / DNSBL / DBL) Provider.
 *
 * Queries administrator-configured RBL/DBL zones from Module #80 (`p_mod_integrations_records`,
 * driver = `dns_rbl`) with zero hardcoded external hostnames. Returns safe neutral fallback
 * when no zones are configured.
 */
final readonly class DnsRblProvider
{
    private const string PROVIDER_NAME = 'DNS RBL / DBL Inspector';
    private const int MAX_ZONES_PER_CHECK = 6;

    /**
     * @param Closure(string): list<string>|null $dnsAResolver Optional A-record resolver (`127.0.0.x`) for testing.
     */
    public function __construct(
        private ?Closure $dnsAResolver = null
    ) {
    }

    /**
     * Checks an IPv4/IPv6 address against configured DNSBL zones.
     *
     * @param array<string, mixed> $config Integration `config_parameters` (`ip_zones` array or comma-separated).
     */
    public function checkIp(string $ip, array $config): SecurityCheckResult
    {
        $cleanIp = trim($ip);
        $zones = $this->extractZones($config, 'ip_zones', 'zones');
        $reversed = ($cleanIp !== '' && $zones !== [] && filter_var($cleanIp, FILTER_VALIDATE_IP) !== false)
            ? $this->reverseIpForDnsbl($cleanIp)
            : null;
        if ($reversed === null) {
            return $this->buildCleanResult('ip_rbl', $cleanIp, []);
        }

        $hits = [];
        foreach ($zones as $zone) {
            $codes = $this->resolveLoopbackResponses($reversed . '.' . $zone);
            if ($codes !== []) {
                $hits[$zone] = $codes;
            }
        }

        if ($hits !== []) {
            $listedZones = implode(', ', array_keys($hits));
            return new SecurityCheckResult(
                type: 'ip_rbl',
                target: $cleanIp,
                isSafe: false,
                status: 'malicious',
                summary: sprintf('Sender IP %s is listed on DNSBL (%s).', $cleanIp, $listedZones),
                provider: self::PROVIDER_NAME,
                details: ['listed_zones' => $hits, 'checked_zones' => $zones],
                cachedTtl: 3600,
                threatScore: 85
            );
        }

        return $this->buildCleanResult('ip_rbl', $cleanIp, $zones);
    }

    /**
     * Checks a sender or link domain against configured Domain Blocklist (DBL) zones.
     *
     * @param array<string, mixed> $config Integration `config_parameters` (`domain_zones` array or CSV).
     */
    public function checkDomain(string $domain, array $config): SecurityCheckResult
    {
        $cleanDomain = strtolower(trim($domain, " \t\n\r\0\x0B."));
        $zones = $this->extractZones($config, 'domain_zones');
        if ($cleanDomain === '' || $zones === [] || filter_var($cleanDomain, FILTER_VALIDATE_IP) !== false) {
            return $this->buildCleanResult('domain_dbl', $cleanDomain, []);
        }

        $hits = [];
        foreach ($zones as $zone) {
            $lookupHost = $cleanDomain . '.' . $zone;
            $codes = $this->resolveLoopbackResponses($lookupHost);
            if ($codes !== []) {
                $hits[$zone] = $codes;
            }
        }

        if ($hits !== []) {
            $listedZones = implode(', ', array_keys($hits));
            return new SecurityCheckResult(
                type: 'domain_dbl',
                target: $cleanDomain,
                isSafe: false,
                status: 'malicious',
                summary: sprintf('Domain %s is listed on DBL (%s).', $cleanDomain, $listedZones),
                provider: self::PROVIDER_NAME,
                details: ['listed_zones' => $hits, 'checked_zones' => $zones],
                cachedTtl: 3600,
                threatScore: 90
            );
        }

        return $this->buildCleanResult('domain_dbl', $cleanDomain, $zones);
    }

    /**
     * @param array<string, mixed> $config
     * @return list<string>
     */
    private function extractZones(array $config, string $primaryKey, ?string $fallbackKey = null): array
    {
        $raw = $config[$primaryKey] ?? ($fallbackKey !== null ? ($config[$fallbackKey] ?? []) : []);
        $items = [];
        if (is_string($raw)) {
            $items = explode(',', $raw);
        } elseif (is_array($raw)) {
            $items = $raw;
        }
        $valid = [];

        foreach ($items as $item) {
            if (!is_string($item)) {
                continue;
            }
            $zone = strtolower(trim($item, " \t\n\r\0\x0B."));
            if ($zone !== '' && preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $zone) === 1) {
                $valid[] = $zone;
            }
            if (count($valid) >= self::MAX_ZONES_PER_CHECK) {
                break;
            }
        }

        return array_values(array_unique($valid));
    }

    private function reverseIpForDnsbl(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return implode('.', array_reverse(explode('.', $ip)));
        }

        $reversed = null;
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = inet_pton($ip);
            $hex = $packed !== false ? (unpack('H*hex', $packed)['hex'] ?? '') : '';
            if (is_string($hex) && $hex !== '') {
                $reversed = implode('.', array_reverse(str_split($hex)));
            }
        }

        return $reversed;
    }

    /**
     * Only treats valid `127.0.0.2..127.0.1.254` DNSBL return codes as positive listings
     * (ignoring open-resolver block responses like `127.255.255.254` / `127.255.255.255`).
     *
     * @return list<string>
     */
    private function resolveLoopbackResponses(string $lookupHost): array
    {
        $records = $this->dnsAResolver !== null
            ? ($this->dnsAResolver)($lookupHost)
            : $this->queryNativeDnsA($lookupHost);

        $matches = [];
        foreach ($records as $ip) {
            if (preg_match('/^127\.0\.(?:0\.[2-9]|0\.[1-9]\d|0\.1\d\d|0\.2[0-4]\d|0\.25[0-4]|1\.\d+)$/', $ip) === 1) {
                $matches[] = $ip;
            }
        }

        return $matches;
    }

    /**
     * @return list<string>
     */
    private function queryNativeDnsA(string $host): array
    {
        set_error_handler(static fn(): bool => true);
        try {
            $records = dns_get_record($host, DNS_A);
        } finally {
            restore_error_handler();
        }
        if (!is_array($records)) {
            return [];
        }

        $ips = [];
        foreach ($records as $row) {
            if (is_string($row['ip'] ?? null) && $row['ip'] !== '') {
                $ips[] = $row['ip'];
            }
        }

        return $ips;
    }

    /**
     * @param list<string> $checkedZones
     */
    private function buildCleanResult(string $type, string $target, array $checkedZones): SecurityCheckResult
    {
        return new SecurityCheckResult(
            type: $type,
            target: $target,
            isSafe: true,
            status: 'safe',
            summary: sprintf('Target %s is clean across configured RBL zones.', $target),
            provider: self::PROVIDER_NAME,
            details: ['listed_zones' => [], 'checked_zones' => $checkedZones],
            cachedTtl: 3600,
            threatScore: 0
        );
    }
}
