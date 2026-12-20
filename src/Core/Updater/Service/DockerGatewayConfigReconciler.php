<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Dto\InstallBlueprintDto;
use App\Core\Installer\Orchestrator\DockerNginxConfigRenderer;
use App\Core\Installer\Service\DockerTierManifestResolver;
use App\Core\Installer\Service\TopologyManifestWriter;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use Exception;

/**
 * Reconciles `config/docker/nginx-gateway.generated.conf` during platform upgrades (`PostUpdateFinalizerService`)
 * so existing Docker stacks gain new Nginx locations (`/assets/theme-tokens/`, `/__ammonly_503.html`), `gzip`,
 * and `365d` immutable caching rules while preserving configured tier domains and TLS certificate paths.
 */
final readonly class DockerGatewayConfigReconciler
{
    public const string RELATIVE_NGINX_PATH = '/config/docker/nginx-gateway.generated.conf';
    private const string DEFAULT_CERT_PATH = '/etc/ammonly/tls/fullchain.pem';
    private const string DEFAULT_KEY_PATH = '/etc/ammonly/tls/privkey.pem';
    private const string LETSENCRYPT_CERT_PATH = '/etc/letsencrypt/live/ammonly/fullchain.pem';
    private const string LETSENCRYPT_KEY_PATH = '/etc/letsencrypt/live/ammonly/privkey.pem';
    private const string SAFE_CONTAINER_PATH_RX = '#\A/[A-Za-z0-9._/-]{3,240}\z#';

    public static function reconcile(string $projectRoot): bool
    {
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $nginxPath = $root . self::RELATIVE_NGINX_PATH;
        $existingNginx = self::readWritableGatewayConfig($nginxPath);
        if ($existingNginx === null) {
            return false;
        }

        $rendered = self::renderUpdatedGatewayConfig($root, $existingNginx);
        if ($rendered === null || $rendered === $existingNginx) {
            return false;
        }

        return SafeDirectory::writeFileAtomically($nginxPath, $rendered, 0644, 0750);
    }

    private static function readWritableGatewayConfig(string $nginxPath): ?string
    {
        $isWritableTarget = !is_link($nginxPath)
            && is_file($nginxPath)
            && is_readable($nginxPath)
            && is_writable($nginxPath)
            && SafeDirectory::ensureIfWritable(dirname($nginxPath), 0750);
        if (!$isWritableTarget) {
            return null;
        }
        $existing = file_get_contents($nginxPath);

        return is_string($existing) && trim($existing) !== '' ? $existing : null;
    }

    private static function renderUpdatedGatewayConfig(string $root, string $existingNginx): ?string
    {
        try {
            $topology = TopologyManifestWriter::load($root);
            if (is_array($topology) && ($topology['runtime'] ?? InstallBlueprintDto::RUNTIME_DOCKER) === 'native') {
                return null;
            }

            return DockerTierManifestResolver::withScopedRoots(
                [$root],
                static function () use ($root, $topology, $existingNginx): ?string {
                    $blueprint = self::reconstructBlueprint($topology, $existingNginx);
                    if ($blueprint === null) {
                        return null;
                    }
                    $tlsMeta = self::extractTlsMetadata($existingNginx, $topology);
                    $envPath = $root . '/.env.docker';
                    $envVars = !is_link($envPath) ? DockerTierManifestResolver::parseEnvFile($envPath) : [];
                    $renderer = new DockerNginxConfigRenderer(new DockerTierManifestResolver($root));

                    return $renderer->render($blueprint, $tlsMeta, $envVars);
                }
            );
        } catch (Exception $e) {
            error_log('[DockerGatewayConfigReconciler] Skipped gateway config refresh: ' . $e->getMessage());

            return null;
        }
    }

    /** @param array<string, mixed>|null $topology */
    private static function reconstructBlueprint(?array $topology, string $existingNginx): ?InstallBlueprintDto
    {
        $fallback = self::parseExistingNginxTopology($existingNginx);
        $tiers = self::resolveEnabledTiers($topology, $fallback['enabled_tiers']);
        if ($tiers === []) {
            return null;
        }

        $routingMode = self::resolveRoutingMode($topology, $fallback['routing']);
        $baseDomain = self::resolveBaseDomain($topology, $fallback['base_domain']);
        $tierDomains = self::resolveCleanTierDomains($topology, $fallback['domains']);
        [$effectiveMode, $normalizedTiers] = self::resolveEffectiveTopologyAndTiers($tiers);

        return new InstallBlueprintDto(
            topologyMode: $effectiveMode,
            runtimeMode: InstallBlueprintDto::RUNTIME_DOCKER,
            enabledTiers: $normalizedTiers,
            routingMode: $routingMode,
            baseDomain: $baseDomain !== '' ? $baseDomain : 'localhost',
            tierDomains: $tierDomains,
            tlsMode: InstallBlueprintDto::TLS_CLUSTER_CA,
            tlsEmail: null,
            customCertPath: null,
            customKeyPath: null,
            configureFirewall: false,
            nodes: [],
            adminEmail: 'admin@company.local'
        );
    }

    /**
     * @param array<string, mixed>|null $topology
     * @param list<string>              $fallbackTiers
     * @return list<string>
     */
    private static function resolveEnabledTiers(?array $topology, array $fallbackTiers): array
    {
        $raw = is_array($topology['enabled_tiers'] ?? null) && $topology['enabled_tiers'] !== []
            ? $topology['enabled_tiers']
            : $fallbackTiers;

        return self::sanitizeTierList($raw);
    }

    /** @param array<string, mixed>|null $topology */
    private static function resolveRoutingMode(?array $topology, string $fallbackRouting): string
    {
        $raw = is_string($topology['routing'] ?? null) ? trim($topology['routing']) : $fallbackRouting;

        return $raw === InstallBlueprintDto::ROUTING_SUBDOMAINS
            ? InstallBlueprintDto::ROUTING_SUBDOMAINS
            : InstallBlueprintDto::ROUTING_PATHS;
    }

    /** @param array<string, mixed>|null $topology */
    private static function resolveBaseDomain(?array $topology, string $fallbackBase): string
    {
        $raw = is_string($topology['base_domain'] ?? null) && trim($topology['base_domain']) !== ''
            ? $topology['base_domain']
            : $fallbackBase;

        return self::stripPortAndTrim($raw);
    }

    /**
     * @param array<string, mixed>|null $topology
     * @param array<string, string>     $fallbackDomains
     * @return array<string, string>
     */
    private static function resolveCleanTierDomains(?array $topology, array $fallbackDomains): array
    {
        $raw = is_array($topology['domains'] ?? null) && $topology['domains'] !== []
            ? $topology['domains']
            : $fallbackDomains;
        $out = [];
        foreach ($raw as $tierKey => $hostVal) {
            if (!is_string($tierKey) || !is_string($hostVal)) {
                continue;
            }
            $cleanHost = self::stripPortAndTrim($hostVal);
            if ($cleanHost !== '' && $cleanHost !== '_') {
                $out[strtolower(trim($tierKey))] = $cleanHost;
            }
        }

        return $out;
    }

    /**
     * @param list<string> $tiers
     * @return array{0: string, 1: list<string>}
     */
    private static function resolveEffectiveTopologyAndTiers(array $tiers): array
    {
        if (in_array('panel', $tiers, true)) {
            return [InstallBlueprintDto::TOPOLOGY_SINGLE_SERVER, $tiers];
        }

        return [InstallBlueprintDto::TOPOLOGY_STANDALONE_NODE, [$tiers[0]]];
    }

    /**
     * @param array<string, mixed>|null $topology
     * @return array{container_cert_path: string, container_key_path: string}
     */
    private static function extractTlsMetadata(string $existingNginx, ?array $topology): array
    {
        $isLetsEncrypt = is_array($topology)
            && ($topology['tls_mode'] ?? '') === InstallBlueprintDto::TLS_LETSENCRYPT;
        $defaultCert = $isLetsEncrypt ? self::LETSENCRYPT_CERT_PATH : self::DEFAULT_CERT_PATH;
        $defaultKey = $isLetsEncrypt ? self::LETSENCRYPT_KEY_PATH : self::DEFAULT_KEY_PATH;

        $cert = preg_match('/\bssl_certificate\s+([^;\s]+)\s*;/', $existingNginx, $cm) === 1
            && preg_match(self::SAFE_CONTAINER_PATH_RX, $cm[1]) === 1
            ? $cm[1]
            : $defaultCert;
        $key = preg_match('/\bssl_certificate_key\s+([^;\s]+)\s*;/', $existingNginx, $km) === 1
            && preg_match(self::SAFE_CONTAINER_PATH_RX, $km[1]) === 1
            ? $km[1]
            : $defaultKey;

        return [
            'container_cert_path' => $cert,
            'container_key_path'  => $key,
        ];
    }

    /**
     * @return array{
     *     enabled_tiers: list<string>,
     *     routing: string,
     *     base_domain: string,
     *     domains: array<string, string>
     * }
     */
    private static function parseExistingNginxTopology(string $existingNginx): array
    {
        $tiers = preg_match_all('/\bupstream\s+php_([a-z][a-z0-9_-]{0,31})\s*\{/', $existingNginx, $um) > 0
            ? array_values(array_unique($um[1]))
            : [];
        $domains = self::extractSubdomainServerMap($existingNginx);
        $isSubdomains = $domains !== [];

        return [
            'enabled_tiers' => $tiers !== [] ? $tiers : ['panel'],
            'routing'       => $isSubdomains
                ? InstallBlueprintDto::ROUTING_SUBDOMAINS
                : InstallBlueprintDto::ROUTING_PATHS,
            'base_domain'   => $isSubdomains
                ? self::deriveBaseDomainFromSubdomains($domains)
                : self::extractSingleServerHost($existingNginx),
            'domains'       => $domains,
        ];
    }

    /** @return array<string, string> */
    private static function extractSubdomainServerMap(string $existingNginx): array
    {
        $noNextServer = '(?:(?!\bserver\s*\{).)*?';
        $pattern = '/\bserver\s*\{' . $noNextServer . '\blisten\s+443\b' . $noNextServer
            . '\bserver_name\s+([^;\r\n]+);' . $noNextServer
            . '\bfastcgi_param\s+AMMONLY_APP_PROFILE\s+([a-z][a-z0-9_-]{0,31})\s*;/s';
        if (preg_match_all($pattern, $existingNginx, $matches, PREG_SET_ORDER) <= 0) {
            return [];
        }
        $domains = [];
        foreach ($matches as $match) {
            $primary = self::firstNonCatchAllHost($match[1]);
            if ($primary !== '') {
                $domains[$match[2]] = $primary;
            }
        }

        return $domains;
    }

    private static function extractSingleServerHost(string $existingNginx): string
    {
        $noNextServer = '(?:(?!\bserver\s*\{).)*?';
        $pattern = '/\bserver\s*\{' . $noNextServer . '\blisten\s+443\b[^;]*;' . $noNextServer
            . '\bserver_name\s+([^;\r\n]+);/s';
        if (preg_match_all($pattern, $existingNginx, $matches) > 0) {
            foreach ($matches[1] as $clause) {
                $host = self::firstNonCatchAllHost($clause);
                if ($host !== '') {
                    return $host;
                }
            }
        }

        return 'localhost';
    }

    /** @param array<string, string> $domains */
    private static function deriveBaseDomainFromSubdomains(array $domains): string
    {
        $firstHost = (string) reset($domains);
        $dotPos = strpos($firstHost, '.');

        return $dotPos !== false ? substr($firstHost, $dotPos + 1) : $firstHost;
    }

    private static function firstNonCatchAllHost(string $serverNameClause): string
    {
        foreach (preg_split('/\s+/', trim($serverNameClause)) ?: [] as $cand) {
            $clean = self::stripPortAndTrim($cand);
            if ($clean !== '' && $clean !== '_' && $clean !== 'ingress') {
                return $clean;
            }
        }

        return '';
    }

    /**
     * @param array<mixed> $rawTiers
     * @return list<string>
     */
    private static function sanitizeTierList(array $rawTiers): array
    {
        $out = [];
        foreach ($rawTiers as $item) {
            if (is_string($item) && preg_match('/\A[a-z][a-z0-9_-]{0,31}\z/', strtolower(trim($item))) === 1) {
                $out[] = strtolower(trim($item));
            }
        }

        return array_values(array_unique($out));
    }

    private static function stripPortAndTrim(string $rawHost): string
    {
        return (string) preg_replace('/:\d+\z/', '', strtolower(trim($rawHost)));
    }
}
