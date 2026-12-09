<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Dto\InstallBlueprintDto;
use App\Core\Installer\Dto\InstallNodeSpecDto;
use InvalidArgumentException;
use JsonException;

/**
 * Loads, validates, and exports JSON installation blueprints and .secrets.env credential maps.
 */
final readonly class InstallConfigFileLoader
{
    public function __construct(
        private ?string $rootDir = null,
    ) {
    }

    /**
     * Loads and validates an InstallBlueprintDto from a JSON file path.
     */
    public function loadFromFile(string $configPath): InstallBlueprintDto
    {
        if (!is_file($configPath) || !is_readable($configPath)) {
            throw new InvalidArgumentException(
                sprintf("Configuration file not found or unreadable: '%s'.", $configPath)
            );
        }

        $raw = (string) file_get_contents($configPath);
        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException(
                sprintf("Malformed JSON in '%s': %s", $configPath, $e->getMessage()),
                0,
                $e
            );
        }

        if (!is_array($decoded)) {
            throw new InvalidArgumentException('Installation configuration root must be a JSON object.');
        }

        return DockerTierManifestResolver::withScopedRoots(
            $this->collectCandidateSearchRoots($configPath),
            fn(): InstallBlueprintDto => $this->hydrateBlueprint($decoded)
        );
    }

    /** @return list<string> */
    private function collectCandidateSearchRoots(string $configPath): array
    {
        $roots = [];
        if ($this->rootDir !== null && trim($this->rootDir) !== '') {
            $roots[] = rtrim($this->rootDir, '/\\');
        }
        $cursor = dirname((string) (realpath($configPath) ?: $configPath));
        for ($depth = 0; $depth < 5 && $cursor !== '' && $cursor !== dirname($cursor); $depth++) {
            if (is_dir($cursor . '/extensions') || is_dir($cursor . '/profiles')) {
                $roots[] = $cursor;
            }
            $cursor = dirname($cursor);
        }

        return array_values(array_unique($roots));
    }

    /**
     * Parses a KEY=VALUE secrets file (.secrets.env) without polluting process environment unless requested.
     *
     * @return array<string, string>
     */
    public function loadSecretsEnvFile(string $secretsPath): array
    {
        if (!is_file($secretsPath) || !is_readable($secretsPath)) {
            throw new InvalidArgumentException(sprintf("Secrets file not found or unreadable: '%s'.", $secretsPath));
        }

        $lines = file($secretsPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return [];
        }

        $secrets = [];
        foreach ($lines as $line) {
            $parsed = $this->parseSecretsEnvLine($line);
            if ($parsed !== null) {
                $secrets[$parsed[0]] = $parsed[1];
            }
        }

        return $secrets;
    }

    /** @return array{0: string, 1: string}|null */
    private function parseSecretsEnvLine(string $line): ?array
    {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($trimmed, '=')) {
            return null;
        }
        [$key, $val] = explode('=', $trimmed, 2);
        $cleanKey = trim($key);
        if (str_starts_with($cleanKey, 'export ')) {
            $cleanKey = trim(substr($cleanKey, 7));
        }
        $cleanVal = $this->unquoteEnvValue(trim($val));

        return $cleanKey !== '' ? [$cleanKey, $cleanVal] : null;
    }

    private function unquoteEnvValue(string $cleanVal): string
    {
        if (strlen($cleanVal) < 2) {
            return $cleanVal;
        }
        $isDoubleQuoted = $cleanVal[0] === '"' && str_ends_with($cleanVal, '"');
        $isSingleQuoted = $cleanVal[0] === "'" && str_ends_with($cleanVal, "'");

        return ($isDoubleQuoted || $isSingleQuoted) ? substr($cleanVal, 1, -1) : $cleanVal;
    }

    /**
     * Resolves a secret by environment key name from loaded secrets map, $_ENV, $_SERVER, or getenv().
     *
     * @param array<string, string> $secretsMap
     */
    public function resolveSecret(string $envKey, array $secretsMap = []): string
    {
        $cleanKey = trim($envKey);
        if ($cleanKey === '') {
            return '';
        }

        $candidates = [
            $secretsMap[$cleanKey] ?? null,
            $_ENV[$cleanKey] ?? null,
            $_SERVER[$cleanKey] ?? null,
            getenv($cleanKey) ?: null,
        ];
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * Exports a validated blueprint to a JSON configuration file (0640 permissions, zero plaintext passwords).
     */
    public function exportBlueprint(InstallBlueprintDto $blueprint, string $targetPath): void
    {
        $encoded = json_encode(
            $blueprint->toConfigArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        InstallerFileSystemHelper::writeFile($targetPath, $encoded . "\n", 0640);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function hydrateBlueprint(array $data): InstallBlueprintDto
    {
        $topology = $this->extractMap($data, 'topology');
        $security = $this->extractMap($data, 'security');
        $tls = $this->extractMap($security, 'tls');
        $admin = $this->extractMap($data, 'admin');
        $db = $this->extractMap($data, 'database');
        $packages = $this->extractMap($data, 'packages');
        $docker = $this->extractMap($data, 'docker');
        $sshDefaults = $this->extractMap($data, 'ssh_defaults');

        $rawTiers = is_array($topology['enabled_tiers'] ?? null) ? $topology['enabled_tiers'] : ['panel'];
        $enabledTiers = array_values(array_map(static fn(mixed $v): string => (string) $v, $rawTiers));
        $languages = $this->extractStringList($packages['languages'] ?? []);
        $templates = $this->extractStringList($packages['templates'] ?? []);
        $tierDomains = $this->extractStringMap($topology['tier_domains'] ?? []);

        $baseDomain = (string) ($topology['base_domain'] ?? 'localhost');
        $nodes = $this->parseNodeSpecs($data['nodes'] ?? [], $sshDefaults, $baseDomain);

        $defaultRouting = ($baseDomain !== 'localhost' && filter_var($baseDomain, FILTER_VALIDATE_IP) === false)
            ? InstallBlueprintDto::ROUTING_SUBDOMAINS
            : InstallBlueprintDto::ROUTING_PATHS;

        return new InstallBlueprintDto(
            topologyMode: (string) ($topology['mode'] ?? InstallBlueprintDto::TOPOLOGY_SINGLE_SERVER),
            runtimeMode: (string) ($topology['runtime'] ?? InstallBlueprintDto::RUNTIME_DOCKER),
            enabledTiers: $enabledTiers,
            routingMode: (string) ($topology['routing'] ?? $defaultRouting),
            baseDomain: $baseDomain,
            tierDomains: $tierDomains,
            tlsMode: (string) ($tls['mode'] ?? ''),
            tlsEmail: $this->extractScalarString($tls, 'email'),
            customCertPath: $this->extractScalarString($tls, 'cert_path'),
            customKeyPath: $this->extractScalarString($tls, 'key_path'),
            configureFirewall: (bool) ($security['configure_ufw'] ?? false),
            nodes: $nodes,
            adminEmail: (string) ($admin['email'] ?? ''),
            adminPasswordEnv: (string) ($admin['password_env'] ?? 'AMMONLY_ADMIN_PASS'),
            dbHost: (string) ($db['host'] ?? '127.0.0.1'),
            dbPort: (int) ($db['port'] ?? 3306),
            dbName: (string) ($db['name'] ?? 'ammonly_dev'),
            dbAdminUser: (string) ($db['admin_user'] ?? 'root'),
            dbAdminPassEnv: (string) ($db['admin_password_env'] ?? 'AMMONLY_DB_ADMIN_PASS'),
            languages: $languages,
            templates: $templates,
            dockerPanelWritableCode: (bool) ($docker['panel_writable_code'] ?? false),
            sshKnownHostsPath: $this->extractScalarString($sshDefaults, 'known_hosts_path'),
            dockerImageDigests: $this->extractStringMap($docker['image_digests'] ?? []),
        );
    }

    /**
     * @param array<string, mixed> $sshDefaults
     * @return list<InstallNodeSpecDto>
     */
    private function parseNodeSpecs(mixed $rawNodes, array $sshDefaults, string $baseDomain): array
    {
        if (!is_array($rawNodes)) {
            return [];
        }

        $defaults = [
            'user' => (string) ($sshDefaults['user'] ?? 'root'),
            'port' => (int) ($sshDefaults['port'] ?? 22),
            'key_path' => $this->extractScalarString($sshDefaults, 'key_path'),
            'known_hosts_path' => $this->extractScalarString($sshDefaults, 'known_hosts_path'),
            'password_env' => $this->extractScalarString($sshDefaults, 'password_env'),
            'sudo' => (bool) ($sshDefaults['sudo'] ?? true),
            'install_dir' => (string) ($sshDefaults['install_dir'] ?? '/opt/ammonly'),
        ];

        $nodes = [];
        foreach ($rawNodes as $key => $spec) {
            if (is_array($spec)) {
                $nodes[] = $this->hydrateSingleNodeSpec($key, $spec, $defaults, $baseDomain);
            }
        }

        return $nodes;
    }

    /**
     * @param array<string, mixed> $spec
     * @param array{
     *     user: string, port: int, key_path: ?string, known_hosts_path: ?string,
     *     password_env: ?string, sudo: bool, install_dir: string
     * } $defaults
     */
    private function hydrateSingleNodeSpec(
        int|string $key,
        array $spec,
        array $defaults,
        string $baseDomain,
    ): InstallNodeSpecDto {
        $tier = (string) ($spec['tier'] ?? (is_string($key) ? $key : ''));
        $defaultNodeDomain = $tier !== '' ? ($tier . '.' . $baseDomain) : $baseDomain;

        return new InstallNodeSpecDto(
            tier: $tier,
            hostIp: (string) ($spec['ip'] ?? ($spec['host'] ?? '')),
            domain: (string) ($spec['domain'] ?? $defaultNodeDomain),
            sshUser: (string) ($spec['ssh_user'] ?? $defaults['user']),
            sshPort: (int) ($spec['ssh_port'] ?? $defaults['port']),
            sshKeyPath: $this->extractScalarString($spec, 'ssh_key_path') ?? $defaults['key_path'],
            sshOptions: [
                'password_env' => $this->extractScalarString($spec, 'ssh_password_env') ?? $defaults['password_env'],
                'sudo' => array_key_exists('sudo', $spec) ? (bool) $spec['sudo'] : $defaults['sudo'],
                'install_dir' => (string) ($spec['install_dir'] ?? $defaults['install_dir']),
                'host_key' => $this->extractScalarString($spec, 'ssh_host_key'),
                'host_key_fingerprint' => $this->extractScalarString($spec, 'ssh_host_key_fingerprint'),
                'known_hosts_path' => $this->extractScalarString($spec, 'ssh_known_hosts_path')
                    ?? $defaults['known_hosts_path'],
            ]
        );
    }

    /**
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private function extractMap(array $source, string $key): array
    {
        return is_array($source[$key] ?? null) ? $source[$key] : [];
    }

    /** @param array<string, mixed> $source */
    private function extractScalarString(array $source, string $key): ?string
    {
        return isset($source[$key]) && is_scalar($source[$key]) ? (string) $source[$key] : null;
    }

    /** @return array<string, string> */
    private function extractStringMap(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $result = [];
        foreach ($raw as $k => $v) {
            if (is_string($k) && is_scalar($v)) {
                $result[$k] = (string) $v;
            }
        }

        return $result;
    }

    /** @return list<string> */
    private function extractStringList(mixed $raw): array
    {
        if (is_string($raw)) {
            return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn(string $v) => $v !== ''));
        }
        if (!is_array($raw)) {
            return [];
        }
        $list = [];
        foreach ($raw as $item) {
            if (is_scalar($item) && trim((string) $item) !== '') {
                $list[] = trim((string) $item);
            }
        }

        return $list;
    }
}
