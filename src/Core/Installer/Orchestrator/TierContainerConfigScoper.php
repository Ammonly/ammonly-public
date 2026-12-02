<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Orchestrator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Dto\DockerTierDescriptor;
use App\Core\Installer\Service\DockerTierManifestResolver;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use App\Shared\Infrastructure\Config\InstanceConfigTemplateRenderer;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Generates strictly tier-scoped `config/settings/*.php` files for isolated Docker containers.
 *
 * Guarantees least-privilege secret compartmentalization: non-Panel workload containers receive
 * ONLY their own `usr_<tier>` database credentials, zero `schema_admin` DDL credentials, and
 * zero peer-tier HMAC signing secrets.
 */
final readonly class TierContainerConfigScoper
{
    public function __construct(
        private InstanceConfigTemplateRenderer $renderer = new InstanceConfigTemplateRenderer()
    ) {
    }

    /**
     * Renders tier-scoped `config/settings/*.php` payloads for a target container.
     *
     * @return array<string, string> Map of filename (`database.php`, `security.php`, ...) to PHP code.
     */
    public function renderScopedConfigs(string $rootDir, string $tier): array
    {
        $normalizedTier = strtolower(trim($tier));
        $desc = (new DockerTierManifestResolver($rootDir))->resolve($normalizedTier);
        if ($desc === null) {
            throw new InvalidArgumentException(
                sprintf("Unsupported tier '%s' for container config scoping.", $tier)
            );
        }
        $canonicalTier = $desc->name;
        $files = [];

        $dbRaw = $this->readPhpArray(InstanceConfigPaths::databaseFile($rootDir));
        if ($dbRaw !== []) {
            $files['database.php'] = $this->renderScopedDatabase($dbRaw, $canonicalTier, $desc);
        }

        $secRaw = $this->readPhpArray(InstanceConfigPaths::securityFile($rootDir));
        if ($secRaw !== []) {
            $files['security.php'] = $this->renderScopedSecurity($secRaw, $canonicalTier, $desc->isPanel);
        }

        $apiRaw = $this->readPhpArray(InstanceConfigPaths::apiFile($rootDir));
        if ($apiRaw !== []) {
            $files['api.php'] = $this->renderScopedApi($apiRaw, $canonicalTier, $desc->isPanel, $rootDir);
        }

        $intRaw = $this->readPhpArray(InstanceConfigPaths::integrationsFile($rootDir));
        if ($intRaw !== []) {
            $files['integrations.php'] = $this->renderScopedIntegrations($intRaw, $desc->mountsExtensions);
        }

        $instRaw = $this->readPhpArray(InstanceConfigPaths::installedFile($rootDir));
        if ($instRaw !== [] || $files !== []) {
            $installedAt = isset($instRaw['installed_at']) && is_string($instRaw['installed_at'])
                && trim($instRaw['installed_at']) !== ''
                ? trim($instRaw['installed_at'])
                : (new DateTimeImmutable())->format('c');
            $files['installed.php'] = $this->renderer->renderInstalledConfig(
                true,
                $canonicalTier,
                [$canonicalTier],
                $installedAt
            );
        }

        return $files;
    }

    /**
     * @param array<string, mixed> $dbRaw
     */
    private function renderScopedDatabase(array $dbRaw, string $tier, DockerTierDescriptor $desc): string
    {
        $baseDb = is_array($dbRaw['db'] ?? null) ? $dbRaw['db'] : [];
        $allTiers = is_array($baseDb['tiers'] ?? null) ? $baseDb['tiers'] : [];
        $tierOverride = is_array($allTiers[$tier] ?? null) ? $allTiers[$tier] : [];

        $primary = [
            'host'         => (string) ($tierOverride['host'] ?? ($baseDb['host'] ?? 'db_mysql')),
            'port'         => (int) ($tierOverride['port'] ?? ($baseDb['port'] ?? 3306)),
            'dbname'       => (string) ($tierOverride['dbname'] ?? ($baseDb['dbname'] ?? 'ammonly_dev')),
            'username'     => (string) ($tierOverride['username'] ?? ('usr_' . $tier)),
            'password'     => (string) ($tierOverride['password']
                ?? (($baseDb['username'] ?? '') === 'usr_' . $tier ? ($baseDb['password'] ?? '') : '')),
            'charset'      => (string) ($tierOverride['charset'] ?? ($baseDb['charset'] ?? 'utf8mb4')),
            'table_prefix' => (string) ($tierOverride['table_prefix'] ?? $desc->prefix),
        ];

        $scopedTiers = $desc->isPanel && $tierOverride !== [] ? [$tier => $primary] : [];
        $scopedSchemaAdmin = $desc->isPanel && is_array($baseDb['schema_admin'] ?? null)
            ? $baseDb['schema_admin']
            : [];

        return $this->renderer->renderDatabaseConfig($primary, $scopedTiers, $scopedSchemaAdmin);
    }

    /**
     * @param array<string, mixed> $secRaw
     */
    private function renderScopedSecurity(array $secRaw, string $tier, bool $isPanel): string
    {
        $masterAppKey = (string) ($secRaw['app_key'] ?? '');
        /** @var list<string> $previousKeys */
        $previousKeys = $isPanel && is_array($secRaw['previous_keys'] ?? null)
            ? array_values(array_filter(array_map('strval', $secRaw['previous_keys'])))
            : [];
        $scopedTierKeys = $this->extractScopedTierKeys($secRaw['tier_keys'] ?? null, $tier, $isPanel);
        [$scopedActorPriv, $actorPub] = $this->resolveScopedActorKeys($secRaw, $tier, $isPanel);
        $scopedAppKey = ($isPanel || $masterAppKey === '')
            ? $masterAppKey
            : bin2hex(hash_hkdf('sha256', $masterAppKey, 32, 'ammonly-tier-app-key:' . $tier));

        return $this->renderer->renderSecurityConfig(
            $scopedAppKey,
            $previousKeys,
            $scopedTierKeys,
            $scopedActorPriv,
            $actorPub
        );
    }

    /** @return array<string, string> */
    private function extractScopedTierKeys(mixed $rawTierKeys, string $tier, bool $isPanel): array
    {
        if (!is_array($rawTierKeys)) {
            return [];
        }
        $scoped = [];
        foreach ($rawTierKeys as $peerTier => $secret) {
            $valid = is_string($peerTier) && is_string($secret) && trim($secret) !== '';
            if ($valid && ($isPanel || $peerTier === $tier)) {
                $scoped[$peerTier] = trim($secret);
            }
        }

        return $scoped;
    }

    /**
     * Resolves explicit Ed25519 actor keys without deriving Panel's signing key from master `$appKey`.
     *
     * @param array<string, mixed> $secRaw
     * @return array{0: string, 1: string}
     */
    private function resolveScopedActorKeys(array $secRaw, string $tier, bool $isPanel): array
    {
        $priv = ($isPanel && is_string($secRaw['actor_private_key'] ?? null)) ? trim($secRaw['actor_private_key']) : '';
        $pub = is_string($secRaw['actor_public_key'] ?? null) ? trim($secRaw['actor_public_key']) : '';

        return [$tier === 'panel' ? $priv : '', $pub];
    }

    /**
     * @param array<string, mixed> $apiRaw
     */
    private function renderScopedApi(
        array $apiRaw,
        string $tier = 'panel',
        bool $isPanel = true,
        string $rootDir = '',
    ): string {
        $token = $isPanel ? (string) ($apiRaw['system_api_token'] ?? '') : '';
        $domains = is_array($apiRaw['domains'] ?? null) ? $apiRaw['domains'] : [];
        $baseUrl = (string) ($domains['base_url'] ?? '');
        /** @var list<string> $allowed */
        $allowed = is_array($domains['allowed'] ?? null)
            ? array_values(array_map('strval', $domains['allowed']))
            : [];
        $tierUrls = $this->extractStringMap($domains['tiers'] ?? null);
        if ($rootDir !== '') {
            $topo = \App\Core\Installer\Service\TopologyApiDomainsResolver::resolveFromRootDir(
                $rootDir,
                $baseUrl,
                $allowed,
                $tierUrls
            );
            $baseUrl = $topo['base_url'] ?? $baseUrl;
            $allowed = $topo['allowed'] ?? $allowed;
            $tierUrls = $topo['tiers'] ?? $tierUrls;
        }
        if (isset($tierUrls[$tier]) && trim($tierUrls[$tier]) !== '') {
            $baseUrl = trim($tierUrls[$tier]);
        }
        $allowed = $this->mergeTierHosts($allowed, $tierUrls);

        return $this->renderer->renderApiConfig($token, $baseUrl, $allowed, $tierUrls);
    }

    /**
     * @return array<string, string>
     */
    private function extractStringMap(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /**
     * @param list<string> $allowed
     * @param array<string, string> $tierUrls
     * @return list<string>
     */
    private function mergeTierHosts(array $allowed, array $tierUrls): array
    {
        foreach ($tierUrls as $candidateUrl) {
            $parsedHost = parse_url($candidateUrl, PHP_URL_HOST);
            if (is_string($parsedHost) && $parsedHost !== '' && !in_array($parsedHost, $allowed, true)) {
                $allowed[] = $parsedHost;
            }
        }
        return $allowed;
    }

    /**
     * @param array<string, mixed> $intRaw
     */
    private function renderScopedIntegrations(array $intRaw, bool $mountsExtensions): string
    {
        $maps = is_array($intRaw['maps'] ?? null) ? $intRaw['maps'] : [];
        $mail = is_array($intRaw['mail'] ?? null) ? $intRaw['mail'] : [];
        if (!$mountsExtensions) {
            $mail['default_password'] = '';
        }
        $updKey = isset($intRaw['updater']['public_key']) && is_string($intRaw['updater']['public_key'])
            ? $intRaw['updater']['public_key']
            : '';

        return $this->renderer->renderIntegrationsConfig($maps, $mail, $updKey);
    }

    /**
     * @return array<string, mixed>
     */
    private function readPhpArray(string $filePath): array
    {
        if (!is_file($filePath)) {
            return [];
        }

        $loaded = (static fn(string $path): mixed => require $path)($filePath);

        return is_array($loaded) ? $loaded : [];
    }
}
