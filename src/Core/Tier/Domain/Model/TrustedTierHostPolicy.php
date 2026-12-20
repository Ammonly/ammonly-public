<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;

/**
 * Pure Domain policy validating tier host claims against configured allowed domains and trusted proxies.
 *
 * @package App\Core\Tier\Domain\Model
 */
final class TrustedTierHostPolicy
{
    /** @var list<string> */
    private const array FALLBACK_DOMAINS = ['localhost', '127.0.0.1'];

    /**
     * Resolves and validates the server host from superglobals via ClientIpResolver (proxy-aware).
     *
     * @param array<string, mixed> $serverParams
     */
    public static function resolveTrustedServerHost(array $serverParams, ?string $basePath = null): string
    {
        $host = ClientIpResolver::fromEnvironment()->resolveServerHost($serverParams);

        return ($host !== '' && self::isHostTrusted($host, $basePath)) ? $host : '';
    }

    /**
     * Checks whether a raw HTTP host (optionally with port) is syntactically valid and trusted.
     */
    public static function isHostTrusted(string $rawHost, ?string $basePath = null): bool
    {
        $cleanHost = self::extractCleanHost($rawHost);
        if ($cleanHost === null) {
            return false;
        }

        return array_any(
            self::resolveAllowedDomains($basePath),
            static fn(string $domain): bool =>
                $cleanHost === $domain || str_ends_with($cleanHost, '.' . $domain)
        );
    }

    /**
     * Extracts a normalized lowercase hostname after rejecting malformed characters or ports.
     */
    public static function extractCleanHost(string $rawHost): ?string
    {
        $trimmed = trim($rawHost);
        if ($trimmed === '' || preg_match('/[\s\/\\\\@#?\0]/', $trimmed) === 1) {
            return null;
        }

        $parts = explode(':', $trimmed);
        if (count($parts) > 2 || (isset($parts[1]) && preg_match('/^\d{1,5}$/', $parts[1]) !== 1)) {
            return null;
        }

        $clean = strtolower(trim($parts[0], " \t\n\r\0\x0B[]"));

        return $clean !== '' ? $clean : null;
    }

    /** @return list<string> */
    private static function resolveAllowedDomains(?string $basePath = null): array
    {
        $resolvedBase = $basePath ?? dirname(__DIR__, 5);
        $configDomains = self::loadConfiguredApiDomains($resolvedBase);
        $clusterDomains = self::loadClusterTrustedHosts($resolvedBase);
        $envRaw = (string) ($_ENV['ALLOWED_DOMAINS'] ?? (getenv('ALLOWED_DOMAINS') ?: ''));
        $envDomains = $envRaw !== '' ? explode(',', $envRaw) : [];
        $merged = self::normalizeDomains(array_merge($configDomains, $clusterDomains, $envDomains));

        return $merged !== [] ? $merged : self::FALLBACK_DOMAINS;
    }

    /** @return list<string> */
    private static function loadClusterTrustedHosts(string $basePath): array
    {
        $clusterDir = rtrim($basePath, '/\\') . '/storage/cluster';
        $hostsFile = $clusterDir . '/trusted_hosts.json';
        if (is_link($clusterDir) || is_link($hostsFile) || !is_file($hostsFile) || !is_readable($hostsFile)) {
            return [];
        }

        $raw = file_get_contents($hostsFile);
        if (!is_string($raw) || $raw === '' || !json_validate($raw)) {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? self::normalizeDomains($decoded) : [];
    }

    /** @return list<string> */
    private static function loadConfiguredApiDomains(string $basePath): array
    {
        $apiFile = rtrim($basePath, '/\\') . '/config/settings/api.php';
        if (!is_file($apiFile) || is_link($apiFile)) {
            return [];
        }

        /** @var mixed $cfg */
        $cfg = (static fn(string $path): mixed => include $path)($apiFile);
        if (!is_array($cfg) || !is_array($cfg['domains'] ?? null)) {
            return [];
        }

        $allowed = is_array($cfg['domains']['allowed'] ?? null) ? $cfg['domains']['allowed'] : [];

        return self::normalizeDomains($allowed);
    }

    /**
     * @param array<int|string, mixed> $domains
     * @return list<string>
     */
    private static function normalizeDomains(array $domains): array
    {
        $normalized = [];
        foreach ($domains as $entry) {
            if (!is_string($entry)) {
                continue;
            }
            $clean = strtolower(trim($entry, " \t\n\r\0\x0B[]"));
            if (str_starts_with($clean, '*.')) {
                $clean = substr($clean, 2);
            }
            if ($clean !== '') {
                $normalized[] = $clean;
            }
        }

        return array_values(array_unique($normalized));
    }
}
