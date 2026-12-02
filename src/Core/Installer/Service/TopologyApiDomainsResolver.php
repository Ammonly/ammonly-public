<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Dto\InstallBlueprintDto;

/**
 * Derives canonical `config/settings/api.php` domain settings and container `APP_URL` values
 * from persisted `storage/topology.php` manifests or `InstallBlueprintDto` instances.
 */
final readonly class TopologyApiDomainsResolver
{
    /**
     * Resolves merged `base_url`, `allowed`, and `tiers` maps for `InstanceConfigWriter::writeApiConfig()`.
     *
     * @param list<string>          $existingAllowed
     * @param array<string, string> $existingTierUrls
     * @return array{base_url: ?string, allowed: ?list<string>, tiers: ?array<string, string>}
     */
    public static function resolveFromRootDir(
        string $rootDir,
        string $existingBaseUrl = '',
        array $existingAllowed = [],
        array $existingTierUrls = [],
    ): array {
        $manifest = TopologyManifestWriter::load($rootDir);
        if ($manifest === null) {
            return ['base_url' => null, 'allowed' => null, 'tiers' => null];
        }

        return self::resolveFromManifest($manifest, $existingBaseUrl, $existingAllowed, $existingTierUrls);
    }

    /**
     * @param array<string, mixed>  $manifest
     * @param list<string>          $existingAllowed
     * @param array<string, string> $existingTierUrls
     * @return array{base_url: ?string, allowed: list<string>, tiers: array<string, string>}
     */
    public static function resolveFromManifest(
        array $manifest,
        string $existingBaseUrl = '',
        array $existingAllowed = [],
        array $existingTierUrls = [],
    ): array {
        $routing = (string) ($manifest['routing'] ?? InstallBlueprintDto::ROUTING_PATHS);
        $mode = (string) ($manifest['mode'] ?? '');
        $baseDomain = strtolower(trim((string) ($manifest['base_domain'] ?? '')));
        $enabledTiers = is_array($manifest['enabled_tiers'] ?? null)
            ? array_values(array_filter(array_map('strval', $manifest['enabled_tiers'])))
            : [];
        $rawDomains = is_array($manifest['domains'] ?? null) ? $manifest['domains'] : [];

        $allowed = self::collectAllowedDomains($existingAllowed, $baseDomain, $enabledTiers, $rawDomains);
        $tierUrls = self::collectSubdomainTierUrls($routing, $enabledTiers, $rawDomains, $existingTierUrls);
        $resolvedBaseUrl = self::resolveEffectiveBaseUrl(
            $existingBaseUrl,
            $routing,
            $mode,
            $enabledTiers,
            $rawDomains,
            $baseDomain
        );

        return [
            'base_url' => $resolvedBaseUrl,
            'allowed'  => $allowed,
            'tiers'    => $tierUrls,
        ];
    }

    /**
     * @param list<string>          $existingAllowed
     * @param list<string>          $enabledTiers
     * @param array<mixed, mixed>   $rawDomains
     * @return list<string>
     */
    private static function collectAllowedDomains(
        array $existingAllowed,
        string $baseDomain,
        array $enabledTiers,
        array $rawDomains,
    ): array {
        $allowed = [];
        foreach ($existingAllowed as $host) {
            self::appendHost($allowed, (string) $host);
        }
        self::appendHost($allowed, $baseDomain);
        foreach ($enabledTiers as $tier) {
            self::appendHost($allowed, (string) ($rawDomains[$tier] ?? ''));
        }
        foreach ($rawDomains as $tierKey => $domainVal) {
            if (is_string($tierKey) && is_string($domainVal)) {
                self::appendHost($allowed, $domainVal);
            }
        }

        return $allowed;
    }

    /**
     * @param list<string>          $enabledTiers
     * @param array<mixed, mixed>   $rawDomains
     * @param array<string, string> $existingTierUrls
     * @return array<string, string>
     */
    private static function collectSubdomainTierUrls(
        string $routing,
        array $enabledTiers,
        array $rawDomains,
        array $existingTierUrls,
    ): array {
        $tierUrls = $existingTierUrls;
        if ($routing !== InstallBlueprintDto::ROUTING_SUBDOMAINS) {
            return $tierUrls;
        }
        foreach ($enabledTiers as $tier) {
            $tierHost = strtolower(trim((string) ($rawDomains[$tier] ?? '')));
            if ($tierHost !== '' && !isset($tierUrls[$tier])) {
                $tierUrls[$tier] = 'https://' . $tierHost;
            }
        }

        return $tierUrls;
    }

    /**
     * @param list<string>        $enabledTiers
     * @param array<mixed, mixed> $rawDomains
     */
    private static function resolveEffectiveBaseUrl(
        string $existingBaseUrl,
        string $routing,
        string $mode,
        array $enabledTiers,
        array $rawDomains,
        string $baseDomain,
    ): ?string {
        if (trim($existingBaseUrl) !== '') {
            return trim($existingBaseUrl);
        }
        $isSingleTierNode = $mode === InstallBlueprintDto::TOPOLOGY_STANDALONE_NODE || count($enabledTiers) === 1;
        if ($routing === InstallBlueprintDto::ROUTING_SUBDOMAINS && $isSingleTierNode && $enabledTiers !== []) {
            $onlyHost = strtolower(trim((string) ($rawDomains[$enabledTiers[0]] ?? $baseDomain)));

            return $onlyHost !== '' ? 'https://' . $onlyHost : null;
        }

        return ($routing === InstallBlueprintDto::ROUTING_PATHS && $baseDomain !== '')
            ? 'https://' . $baseDomain
            : null;
    }

    /**
     * Resolves canonical external `APP_URL` for a specific Docker container tier from `$blueprint`.
     */
    public static function resolveBlueprintTierAppUrl(InstallBlueprintDto $blueprint, string $tier): string
    {
        $cleanTier = strtolower(trim($tier));
        if ($blueprint->routingMode === InstallBlueprintDto::ROUTING_SUBDOMAINS) {
            $domain = trim((string) ($blueprint->tierDomains[$cleanTier] ?? $blueprint->baseDomain));
            return 'https://' . ($domain !== '' ? $domain : 'localhost');
        }

        $baseHost = trim($blueprint->baseDomain);
        return 'https://' . ($baseHost !== '' ? $baseHost : 'localhost');
    }

    /**
     * @param list<string> $allowed
     */
    private static function appendHost(array &$allowed, string $rawHost): void
    {
        $clean = strtolower(trim($rawHost));
        if ($clean === '') {
            return;
        }
        $parsedHost = str_contains($clean, '://') ? parse_url($clean, PHP_URL_HOST) : $clean;
        if (is_string($parsedHost) && $parsedHost !== '' && !in_array($parsedHost, $allowed, true)) {
            $allowed[] = $parsedHost;
        }
    }
}
