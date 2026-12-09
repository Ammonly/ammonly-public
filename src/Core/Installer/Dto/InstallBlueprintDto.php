<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Service\DockerTierManifestResolver;
use InvalidArgumentException;
use Yiisoft\Validator\Rule\Regex;

/**
 * Validated installation blueprint covering all 3 deployment topologies and explicit TLS choices.
 */
final readonly class InstallBlueprintDto
{
    public const string TOPOLOGY_SINGLE_SERVER = 'single-server';
    public const string TOPOLOGY_DISTRIBUTED_SSH = 'distributed-ssh';
    public const string TOPOLOGY_STANDALONE_NODE = 'standalone-node';

    public const string RUNTIME_DOCKER = 'docker';
    public const string RUNTIME_NATIVE = 'native';

    public const string ROUTING_PATHS = 'paths';
    public const string ROUTING_SUBDOMAINS = 'subdomains';

    public const string TLS_LETSENCRYPT = 'letsencrypt';
    public const string TLS_CLUSTER_CA = 'cluster-ca';
    public const string TLS_CUSTOM_PEM = 'custom-pem';

    private const string ENV_VAR_NAME_REGEX = '/\A[A-Z_][A-Z0-9_]{1,63}\z/';
    private const string DB_NAME_REGEX = '/\A\w{1,64}\z/';
    private const string SHA256_DIGEST_REGEX = '/\Asha256:[a-f0-9]{64}\z/';
    private const array ALLOWED_IMAGE_KEYS = ['ingress', 'mariadb', 'gotenberg', 'certbot', 'php'];
    private const string RFC_HOSTNAME_REGEX =
        '/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/';

    /** @var list<string> */
    public array $enabledTiers;
    public string $baseDomain;
    /** @var array<string, string> */
    public array $tierDomains;
    /** @var array<string, InstallNodeSpecDto> */
    public array $nodesByTier;
    /** @var list<string> */
    public array $languages;
    /** @var list<string> */
    public array $templates;
    public ?string $sshKnownHostsPath;

    /**
     * @param list<string> $enabledTiers
     * @param array<string, string> $tierDomains
     * @param list<InstallNodeSpecDto> $nodes
     * @param list<string> $languages
     * @param list<string> $templates
     * @param array<string, string> $dockerImageDigests
     */
    public function __construct(
        public string $topologyMode,
        public string $runtimeMode,
        array $enabledTiers,
        public string $routingMode,
        string $baseDomain,
        array $tierDomains,
        public string $tlsMode,
        public ?string $tlsEmail,
        public ?string $customCertPath,
        public ?string $customKeyPath,
        public bool $configureFirewall,
        array $nodes,
        public string $adminEmail,
        #[Regex(self::ENV_VAR_NAME_REGEX, message: 'Invalid admin password environment variable name.')]
        public string $adminPasswordEnv = 'AMMONLY_ADMIN_PASS',
        #[Regex('/\A[a-zA-Z0-9._-]{1,253}\z/', message: 'Invalid database host identifier.')]
        public string $dbHost = '127.0.0.1',
        public int $dbPort = 3306,
        #[Regex(self::DB_NAME_REGEX, message: 'Invalid database name identifier.')]
        public string $dbName = 'ammonly_dev',
        #[Regex('/\A[a-zA-Z0-9_.-]{1,32}\z/', message: 'Invalid database administrator username.')]
        public string $dbAdminUser = 'root',
        #[Regex(self::ENV_VAR_NAME_REGEX, message: 'Invalid database password environment variable name.')]
        public string $dbAdminPassEnv = 'AMMONLY_DB_ADMIN_PASS',
        array $languages = [],
        array $templates = [],
        public bool $dockerPanelWritableCode = false,
        ?string $sshKnownHostsPath = null,
        public array $dockerImageDigests = [],
    ) {
        $this->validateModes($topologyMode, $runtimeMode, $routingMode, $tlsMode);
        $this->enabledTiers = $this->normalizeAndValidateTiers($enabledTiers, $topologyMode);
        $this->validateTlsOptions($tlsMode, $tlsEmail, $customCertPath, $customKeyPath);
        $this->validateAdminEmail($adminEmail);
        $this->validateDatabaseAndEnvSettings(
            $dbHost, $dbPort, $dbName, $dbAdminUser, $adminPasswordEnv, $dbAdminPassEnv
        );
        $this->baseDomain = $this->normalizeBaseDomain($baseDomain);

        $indexedNodes = [];
        foreach ($nodes as $node) {
            $this->assertValidHostname($node->domain, "nodes.{$node->tier}.domain");
            $indexedNodes[$node->tier] = $node;
        }
        if ($topologyMode === self::TOPOLOGY_DISTRIBUTED_SSH) {
            foreach ($this->enabledTiers as $tier) {
                if (!isset($indexedNodes[$tier])) {
                    throw new InvalidArgumentException(
                        sprintf("Missing remote node IP specification for enabled tier '%s'.", $tier)
                    );
                }
            }
        }
        $this->nodesByTier = $indexedNodes;
        $this->tierDomains = $this->resolveTierDomains($tierDomains, $this->baseDomain, $routingMode, $indexedNodes);
        $this->languages = $this->normalizePackageCodes($languages, 'languages');
        $this->templates = $this->normalizePackageCodes($templates, 'templates');
        $this->sshKnownHostsPath = $this->normalizeOptionalPath($sshKnownHostsPath, 'ssh_defaults.known_hosts_path');
        $this->assertValidImageDigests($this->dockerImageDigests);
    }

    public function resolveDockerImage(string $serviceKey, string $defaultImage): string
    {
        $key = strtolower(trim($serviceKey));
        $digest = isset($this->dockerImageDigests[$key]) ? strtolower(trim($this->dockerImageDigests[$key])) : '';

        return $digest !== '' ? ($defaultImage . '@' . $digest) : $defaultImage;
    }

    /** @return array<string, mixed> */
    public function toConfigArray(): array
    {
        $nodesOut = [];
        foreach ($this->nodesByTier as $tier => $node) {
            $nodesOut[$tier] = $node->toArray();
        }

        return [
            'version' => 1,
            'topology' => [
                'mode' => $this->topologyMode, 'runtime' => $this->runtimeMode, 'routing' => $this->routingMode,
                'base_domain' => $this->baseDomain, 'enabled_tiers' => $this->enabledTiers,
                'tier_domains' => $this->tierDomains,
            ],
            'security' => [
                'tls' => [
                    'mode' => $this->tlsMode, 'email' => $this->tlsEmail,
                    'cert_path' => $this->customCertPath, 'key_path' => $this->customKeyPath,
                ],
                'configure_ufw' => $this->configureFirewall,
            ],
            'docker' => [
                'panel_writable_code' => $this->dockerPanelWritableCode,
                ...($this->dockerImageDigests !== [] ? ['image_digests' => $this->dockerImageDigests] : []),
            ],
            'ssh_defaults' => ['known_hosts_path' => $this->sshKnownHostsPath],
            'admin' => ['email' => $this->adminEmail, 'password_env' => $this->adminPasswordEnv],
            'database' => [
                'host' => $this->dbHost, 'port' => $this->dbPort, 'name' => $this->dbName,
                'admin_user' => $this->dbAdminUser, 'admin_password_env' => $this->dbAdminPassEnv,
            ],
            'packages' => ['languages' => $this->languages, 'templates' => $this->templates],
            'nodes' => $nodesOut,
        ];
    }

    private function normalizeOptionalPath(?string $rawPath, string $fieldLabel): ?string
    {
        if ($rawPath === null) {
            return null;
        }
        if (preg_match('/[\r\n\0]/', $rawPath) === 1) {
            throw new InvalidArgumentException(
                sprintf('Path for %s contains illegal control characters.', $fieldLabel)
            );
        }
        $trimmed = trim($rawPath);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param list<string> $codes
     * @return list<string>
     */
    private function normalizePackageCodes(array $codes, string $fieldLabel): array
    {
        $normalized = [];
        foreach ($codes as $raw) {
            $code = strtolower(trim($raw));
            if ($code === '') {
                continue;
            }
            if (preg_match('/\A[a-z0-9_-]{2,64}\z/', $code) !== 1) {
                throw new InvalidArgumentException(sprintf("Invalid package code '%s' in %s.", $raw, $fieldLabel));
            }
            $normalized[$code] = true;
        }

        return array_keys($normalized);
    }

    private function validateModes(string $topology, string $runtime, string $routing, string $tls): void
    {
        $validTopologies = [
            self::TOPOLOGY_SINGLE_SERVER,
            self::TOPOLOGY_DISTRIBUTED_SSH,
            self::TOPOLOGY_STANDALONE_NODE,
        ];
        if (!in_array($topology, $validTopologies, true)) {
            throw new InvalidArgumentException(sprintf("Invalid topology mode '%s'.", $topology));
        }
        if (!in_array($runtime, [self::RUNTIME_DOCKER, self::RUNTIME_NATIVE], true)) {
            throw new InvalidArgumentException(sprintf("Invalid runtime mode '%s'.", $runtime));
        }
        if (!in_array($routing, [self::ROUTING_PATHS, self::ROUTING_SUBDOMAINS], true)) {
            throw new InvalidArgumentException(sprintf("Invalid routing mode '%s'.", $routing));
        }
        $validTls = [self::TLS_LETSENCRYPT, self::TLS_CLUSTER_CA, self::TLS_CUSTOM_PEM];
        if (!in_array($tls, $validTls, true)) {
            throw new InvalidArgumentException(
                sprintf("Explicit TLS mode required ('letsencrypt', 'cluster-ca', or 'custom-pem'), got '%s'.", $tls)
            );
        }
    }

    /**
     * @param list<string> $rawTiers
     * @return list<string>
     */
    private function normalizeAndValidateTiers(array $rawTiers, string $topology): array
    {
        $resolver = new DockerTierManifestResolver();
        $discovered = $resolver->discoverAll();
        $selected = [];
        foreach ($rawTiers as $raw) {
            $tier = strtolower(trim($raw));
            if ($tier === '') {
                continue;
            }
            $desc = $discovered[$tier] ?? $resolver->resolve($tier);
            if ($desc === null) {
                throw new InvalidArgumentException(sprintf("Unknown tier '%s' in enabled_tiers.", $raw));
            }
            $selected[$desc->name] = $desc;
        }

        if ($selected === []) {
            throw new InvalidArgumentException('At least one tier must be selected for installation.');
        }

        uasort(
            $selected,
            static fn(DockerTierDescriptor $a, DockerTierDescriptor $b): int => $a->id <=> $b->id
                ?: ($a->name <=> $b->name)
        );
        $ordered = array_keys($selected);

        if ($topology === self::TOPOLOGY_STANDALONE_NODE && count($ordered) !== 1) {
            throw new InvalidArgumentException('Standalone-node mode installs exactly one tier per server.');
        }
        if ($topology !== self::TOPOLOGY_STANDALONE_NODE && !in_array('panel', $ordered, true)) {
            throw new InvalidArgumentException(
                "Control Plane tier 'panel' is required in single-server and distributed-ssh topologies."
            );
        }

        return $ordered;
    }

    private function validateTlsOptions(string $tlsMode, ?string $tlsEmail, ?string $certPath, ?string $keyPath): void
    {
        if ($tlsMode === self::TLS_LETSENCRYPT
            && ($tlsEmail === null || filter_var(trim($tlsEmail), FILTER_VALIDATE_EMAIL) === false)
        ) {
            throw new InvalidArgumentException("Valid contact email is required for 'letsencrypt' TLS mode.");
        }
        if ($tlsMode === self::TLS_CUSTOM_PEM
            && ($certPath === null || trim($certPath) === '' || $keyPath === null || trim($keyPath) === '')
        ) {
            throw new InvalidArgumentException("Certificate and private key paths are required for 'custom-pem'.");
        }
    }

    private function validateAdminEmail(string $email): void
    {
        if (filter_var(trim($email), FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException(sprintf("Invalid administrator email '%s'.", $email));
        }
    }

    private function validateDatabaseAndEnvSettings(
        string $dbHost, int $dbPort, string $dbName, string $dbAdminUser, string $adminPassEnv, string $dbPassEnv,
    ): void {
        if ($dbPort < 1 || $dbPort > 65535) {
            throw new InvalidArgumentException(sprintf("Invalid database port '%d'.", $dbPort));
        }
        if (preg_match(self::DB_NAME_REGEX, $dbName) !== 1) {
            throw new InvalidArgumentException(sprintf("Invalid database name '%s'.", $dbName));
        }
        if (preg_match('/\A[a-zA-Z0-9_.-]{1,32}\z/', $dbAdminUser) !== 1) {
            throw new InvalidArgumentException(sprintf("Invalid database administrator username '%s'.", $dbAdminUser));
        }
        $isValidHost = filter_var($dbHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            || preg_match('/\A[a-zA-Z0-9](?:[a-zA-Z0-9._-]{0,251}[a-zA-Z0-9])?\z/', $dbHost) === 1;
        if (!$isValidHost) {
            throw new InvalidArgumentException(sprintf("Invalid database host '%s'.", $dbHost));
        }
        if (preg_match(self::ENV_VAR_NAME_REGEX, $adminPassEnv) !== 1) {
            throw new InvalidArgumentException(sprintf("Invalid admin password env variable '%s'.", $adminPassEnv));
        }
        if (preg_match(self::ENV_VAR_NAME_REGEX, $dbPassEnv) !== 1) {
            throw new InvalidArgumentException(sprintf("Invalid database password env variable '%s'.", $dbPassEnv));
        }
    }

    /** @param array<string, string> $rawDigests */
    private function assertValidImageDigests(array $rawDigests): void
    {
        foreach ($rawDigests as $rawKey => $rawVal) {
            $key = strtolower(trim((string) $rawKey));
            $val = strtolower(trim((string) $rawVal));
            if ($val === '') {
                continue;
            }
            if (!in_array($key, self::ALLOWED_IMAGE_KEYS, true) || preg_match(self::SHA256_DIGEST_REGEX, $val) !== 1) {
                throw new InvalidArgumentException(
                    sprintf("Invalid Docker image digest override for '%s': '%s'.", $rawKey, $rawVal)
                );
            }
        }
    }

    private function normalizeBaseDomain(string $rawBaseDomain): string
    {
        return $rawBaseDomain === '' ? '' : $this->assertValidHostname($rawBaseDomain, 'base_domain');
    }

    private function assertValidHostname(string $rawHostname, string $fieldLabel): string
    {
        if (preg_match('/[\s\0;{}\'"\\\\`$]/', $rawHostname) === 1) {
            throw new InvalidArgumentException(sprintf("Invalid RFC hostname for %s.", $fieldLabel));
        }

        $normalized = strtolower($rawHostname);
        if ($normalized === '' || preg_match(self::RFC_HOSTNAME_REGEX, $normalized) !== 1) {
            throw new InvalidArgumentException(sprintf("Invalid RFC hostname '%s' for %s.", $rawHostname, $fieldLabel));
        }

        return $normalized;
    }

    /**
     * @param array<string, string>             $explicitDomains
     * @param array<string, InstallNodeSpecDto> $nodes
     * @return array<string, string>
     */
    private function resolveTierDomains(
        array $explicitDomains,
        string $baseDomain,
        string $routingMode,
        array $nodes
    ): array {
        foreach ($explicitDomains as $tierKey => $rawDomain) {
            if ($rawDomain !== '') {
                $this->assertValidHostname($rawDomain, "tier_domains.{$tierKey}");
            }
        }

        $cleanBase = $baseDomain !== '' ? $baseDomain : 'localhost';
        $resolved = [];
        foreach ($this->enabledTiers as $tier) {
            if (isset($explicitDomains[$tier]) && $explicitDomains[$tier] !== '') {
                $resolved[$tier] = $this->assertValidHostname($explicitDomains[$tier], "tier_domains.{$tier}");
            } elseif (isset($nodes[$tier])) {
                $resolved[$tier] = $this->assertValidHostname($nodes[$tier]->domain, "nodes.{$tier}.domain");
            } elseif ($routingMode === self::ROUTING_SUBDOMAINS) {
                $resolved[$tier] = $this->assertValidHostname($tier . '.' . $cleanBase, "tier_domains.{$tier}");
            } else {
                $resolved[$tier] = $this->assertValidHostname($cleanBase, "tier_domains.{$tier}");
            }
        }

        return $resolved;
    }
}
