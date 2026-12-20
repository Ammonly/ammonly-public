<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Orchestrator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Dto\{DockerTierDescriptor, InstallBlueprintDto};
use App\Core\Installer\Service\{DockerTierManifestResolver, InstallerFileSystemHelper, TopologyApiDomainsResolver};
use App\Core\Updater\Service\DockerComposeStackReconciler;

/**
 * Generates selective Docker Compose stacks (`docker-compose.generated.yml`),
 * Nginx TLS Ingress configs (`config/docker/nginx-gateway.generated.conf`), and `.env.docker`
 * strictly scoped to the tiers enabled on the target node.
 */
final readonly class DockerStackTemplateGenerator
{
    public const string SCHEMA_ADMIN_ENV_KEY = 'SQL_PASS_SCHEMA_ADMIN';
    public const string INGRESS_IMAGE = DockerComposeStackReconciler::INGRESS_IMAGE;
    public const string MARIADB_IMAGE = DockerComposeStackReconciler::MARIADB_IMAGE;
    public const string GOTENBERG_IMAGE = DockerComposeStackReconciler::GOTENBERG_IMAGE;
    public const string APP_TMP_TMPFS = DockerComposeStackReconciler::APP_TMP_TMPFS;
    private const string YAML_RESTART_UNLESS_STOPPED = '    restart: unless-stopped';
    private const string YAML_VOLUMES = '    volumes:';
    private const string YAML_NETWORKS = '    networks:';

    /** @var list<string> Application code & runtime directories shared with host for Panel ZIP self-updates. */
    private const array SHARED_CODE_DIRS = [
        'bin', 'config', 'licenses', 'profiles', 'public', 'resources', 'runtime', 'src', 'vendor',
    ];

    private DockerTierManifestResolver $tierResolver;
    private DockerNginxConfigRenderer $nginxRenderer;

    public function __construct(
        private string $rootDir,
        ?DockerNginxConfigRenderer $nginxRenderer = null,
        ?DockerTierManifestResolver $tierResolver = null,
    ) {
        $this->tierResolver = $tierResolver ?? new DockerTierManifestResolver($this->rootDir);
        $this->nginxRenderer = $nginxRenderer ?? new DockerNginxConfigRenderer($this->tierResolver);
    }

    public static function resolveSqlPassEnvKey(string $tier): string
    {
        return DockerTierManifestResolver::sqlPassEnvKeyFor($tier);
    }

    /** @param array<string, mixed> $tlsMeta @param array<string, string> $extraEnv
     *  @return array{compose_path: string, nginx_path: string, env_path: string, env_vars: array<string, string>} */
    public function generate(InstallBlueprintDto $blueprint, array $tlsMeta, array $extraEnv = []): array
    {
        $root = rtrim($this->rootDir, '/\\');
        $envVars = $this->generateOrLoadDockerEnv($blueprint->enabledTiers, $extraEnv);
        $envPath = $root . '/.env.docker';
        $this->writeEnvFile($envPath, $envVars);

        $nginxPath = $root . '/config/docker/nginx-gateway.generated.conf';
        $nginxConf = $this->nginxRenderer->render($blueprint, $tlsMeta, $envVars);
        InstallerFileSystemHelper::writeFile($nginxPath, $nginxConf, 0640);
        InstallerFileSystemHelper::ensureDirectory($root . '/storage/certbot', 0755);

        $composePath = $root . '/docker-compose.generated.yml';
        $composeYaml = $this->renderDockerCompose($blueprint, $tlsMeta, $envVars);
        InstallerFileSystemHelper::writeFile($composePath, $composeYaml, 0640);

        return [
            'compose_path' => $composePath, 'nginx_path' => $nginxPath, 'env_path' => $envPath, 'env_vars' => $envVars,
        ];
    }

    /** @param list<string> $enabledTiers @param array<string, string> $extraEnv @return array<string, string> */
    private function generateOrLoadDockerEnv(array $enabledTiers, array $extraEnv = []): array
    {
        $existing = DockerTierManifestResolver::parseEnvFile(rtrim($this->rootDir, '/\\') . '/.env.docker');
        $vars = [
            'MYSQL_ROOT_PASSWORD'      => $existing['MYSQL_ROOT_PASSWORD'] ?? bin2hex(random_bytes(20)),
            self::SCHEMA_ADMIN_ENV_KEY => $existing[self::SCHEMA_ADMIN_ENV_KEY] ?? bin2hex(random_bytes(20)),
        ];

        $knownTiers = array_values(array_unique([
            ...array_keys($this->tierResolver->discoverAll()),
            ...$enabledTiers,
        ]));
        foreach ($knownTiers as $tier) {
            $envKey = self::resolveSqlPassEnvKey($tier);
            $vars[$envKey] = $existing[$envKey] ?? ($extraEnv[$envKey] ?? bin2hex(random_bytes(20)));
        }
        foreach ($enabledTiers as $tier) {
            $keyUpper = DockerTierManifestResolver::tierKeyEnvKeyFor($tier);
            $vars[$keyUpper] = $existing[$keyUpper] ?? ($extraEnv[$keyUpper] ?? bin2hex(random_bytes(32)));
        }
        foreach ([$existing, $extraEnv] as $sourceMap) {
            foreach ($sourceMap as $key => $val) {
                if (!isset($vars[$key]) && $this->isForwardedDockerEnvKey($key) && trim($val) !== '') {
                    $vars[$key] = trim($val);
                }
            }
        }

        return $vars;
    }

    private function isForwardedDockerEnvKey(string $key): bool
    {
        return preg_match('/\AAMMONLY_(?:INGRESS_|PANEL_|EXT_)[A-Z0-9_]{1,48}\z/', $key) === 1
            || $key === 'AMMONLY_TRUSTED_PROXIES' || $key === 'AMMONLY_TRUST_X_REAL_IP';
    }

    /** @param array<string, string> $vars */
    private function writeEnvFile(string $path, array $vars): void
    {
        $lines = ['# Generated by Ammonly Console Installer — DO NOT COMMIT'];
        foreach ($vars as $k => $v) {
            $lines[] = "{$k}={$v}";
        }
        InstallerFileSystemHelper::writeSecretFile($path, implode("\n", $lines) . "\n", 0600);
    }

    /** @param array<string, mixed> $tlsMeta @param array<string, string> $extraEnv */
    private function renderDockerCompose(InstallBlueprintDto $blueprint, array $tlsMeta, array $envVars): string
    {
        $tiers = $blueprint->enabledTiers;
        $extNetVar = $this->resolveExternalNetworkEnvKey($envVars);
        $lines = ['# Generated by Ammonly Console Installer — Selective Multi-Tier Stack', 'networks:'];
        foreach ($tiers as $tier) {
            $safeTier = DockerTierManifestResolver::assertSafeTierIdentifier($tier);
            $lines[] = "  net_{$safeTier}:\n    driver: bridge\n    name: ammonly_net_{$safeTier}";
        }
        $lines = array_merge($lines, DockerComposeStackReconciler::buildPdfNetworkYamlLines());
        if ($extNetVar !== null) {
            $lines[] = "  ext_source:\n    external: true\n    name: \${{$extNetVar}}";
        }

        $lines[] = "\nvolumes:";
        foreach ($tiers as $tier) {
            $safeTier = DockerTierManifestResolver::assertSafeTierIdentifier($tier);
            $lines[] = "  vol_{$safeTier}_storage:\n    name: ammonly_vol_{$safeTier}_storage";
            $lines[] = "  vol_{$safeTier}_cluster:\n    name: ammonly_vol_{$safeTier}_cluster";
            $lines[] = "  vol_{$safeTier}_settings:\n    name: ammonly_vol_{$safeTier}_settings";
        }
        $lines[] = "  vol_maintenance_lock:\n    name: ammonly_vol_maintenance_lock\n"
            . "  vol_mysql_data:\n    name: ammonly_vol_mysql_data\n\nservices:";
        $lines = array_merge($lines, $this->renderIngressAndDbServices($blueprint, $tlsMeta));
        foreach ($tiers as $tier) {
            $lines = array_merge($lines, $this->renderAppTierService($tier, $blueprint, $envVars));
        }
        $gotenbergImage = $blueprint->resolveDockerImage('gotenberg', self::GOTENBERG_IMAGE);
        return implode("\n", array_merge(
            $lines,
            DockerComposeStackReconciler::buildGotenbergServiceYamlLines($gotenbergImage)
        )) . "\n";
    }

    /** @param array<string, string> $envVars */
    private function resolveExternalNetworkEnvKey(array $envVars): ?string
    {
        foreach (['AMMONLY_PANEL_EXTERNAL_NETWORK', 'AMMONLY_EXT_EXTERNAL_NETWORK'] as $key) {
            if (trim($envVars[$key] ?? '') !== '') {
                return $key;
            }
        }
        return null;
    }

    /** @param array<string, mixed> $tlsMeta @return list<string> */
    private function renderIngressAndDbServices(InstallBlueprintDto $blueprint, array $tlsMeta): array
    {
        $tiers = $blueprint->enabledTiers;
        $tlsMount = ($tlsMeta['mode'] ?? '') === InstallBlueprintDto::TLS_LETSENCRYPT
            ? '      - /etc/letsencrypt:/etc/letsencrypt:ro'
            : '      - ./storage/tls:/etc/ammonly/tls:ro';
        $netLines = array_map(
            static fn(string $t): string => '      - net_' . DockerTierManifestResolver::assertSafeTierIdentifier($t),
            $tiers
        );
        $depLines = array_map(
            static fn(string $t): string => '      - app_' . DockerTierManifestResolver::assertSafeTierIdentifier($t),
            $tiers
        );

        return [
            '  ingress:',
            '    image: ' . $blueprint->resolveDockerImage('ingress', self::INGRESS_IMAGE),
            '    container_name: ammonly_ingress',
            self::YAML_RESTART_UNLESS_STOPPED,
            '    read_only: true',
            "    cap_drop:\n      - ALL",
            "    cap_add:\n      - NET_BIND_SERVICE\n      - CHOWN\n      - SETGID\n      - SETUID",
            "    security_opt:\n      - no-new-privileges:true",
            "    tmpfs:\n      - /var/cache/nginx:rw,noexec,nosuid,size=32m\n"
                . "      - /var/run:rw,noexec,nosuid,size=16m\n      - /tmp:rw,noexec,nosuid,size=16m",
            "    ports:\n      - \"\${AMMONLY_INGRESS_HTTP_BIND:-80}:80\"\n"
                . "      - \"\${AMMONLY_INGRESS_HTTPS_BIND:-443}:443\"",
            self::YAML_VOLUMES,
            '      - ./config/docker/nginx-gateway.generated.conf:/etc/nginx/nginx.conf:ro',
            $tlsMount,
            '      - ./storage/certbot:/var/www/certbot:ro',
            '      - ./public:/var/www/html/public:ro',
            self::YAML_NETWORKS,
            ...$netLines,
            '    depends_on:',
            ...$depLines,
            '  db_mysql:',
            '    image: ' . $blueprint->resolveDockerImage('mariadb', self::MARIADB_IMAGE),
            '    container_name: ammonly_mysql',
            self::YAML_RESTART_UNLESS_STOPPED,
            "    security_opt:\n      - no-new-privileges:true",
            "    command:\n      - --character-set-server=utf8mb4\n      - --collation-server=utf8mb4_unicode_ci\n"
                . "      - --innodb-snapshot-isolation=OFF\n      - --default-time-zone=Europe/Warsaw",
            "    environment:\n      MARIADB_AUTO_UPGRADE: \"1\"\n"
                . "      MYSQL_ROOT_PASSWORD: \${MYSQL_ROOT_PASSWORD}\n      TZ: Europe/Warsaw",
            "    healthcheck:\n      test: [\"CMD-SHELL\", "
                . "\"MYSQL_PWD=\$\$MYSQL_ROOT_PASSWORD mariadb-admin ping -h 127.0.0.1 -uroot --silent\"]\n"
                . "      interval: 3s\n      timeout: 3s\n      retries: 20",
            self::YAML_VOLUMES,
            '      - vol_mysql_data:/var/lib/mysql',
            '      - ./config/docker/mysql-charset.cnf:/etc/mysql/conf.d/charset.cnf:ro',
            self::YAML_NETWORKS,
            ...$netLines,
        ];
    }

    /** @param array<string, string> $envVars @return list<string> */
    private function renderAppTierService(string $tier, InstallBlueprintDto $blueprint, array $envVars): array
    {
        $allEnabledTiers = $blueprint->enabledTiers;
        $desc = $this->tierResolver->resolveOrFallback($tier);
        $safeTier = $desc->name;
        $passVar = $desc->sqlPassEnvKey();
        $appUrl = TopologyApiDomainsResolver::resolveBlueprintTierAppUrl($blueprint, $safeTier);
        $buildSpec = $desc->usesWorkloadDockerTarget
            ? "    build:\n      context: .\n      target: workload-tier\n"
                . "      args:\n        AMMONLY_APP_PROFILE: " . $this->yamlQuote($safeTier)
            : "    build:\n      context: .\n      target: {$safeTier}";

        $envLines = [
            '    environment:',
            '      AMMONLY_APP_PROFILE: ' . $this->yamlQuote($safeTier),
            '      APP_URL: ' . $this->yamlQuote($appUrl),
            '      TZ: Europe/Warsaw', '      DB_HOST: db_mysql',
            '      DB_NAME: ' . $this->yamlQuote($blueprint->dbName),
            '      DB_USER: ' . $this->yamlQuote('usr_' . $safeTier),
            "      DB_PASS: \${{$passVar}}", "      {$passVar}: \${{$passVar}}",
            '      PDF_RENDERER_URL: http://gotenberg:3000',
            '      AMMONLY_MAINTENANCE_LOCK_DIR: /var/www/html/storage/maintenance-lock',
            '      TRUSTED_PROXIES: ${AMMONLY_TRUSTED_PROXIES:-}',
            '      TRUST_X_REAL_IP: ${AMMONLY_TRUST_X_REAL_IP:-0}',
            ...$this->buildAppTierExtraEnvLines($desc, $allEnabledTiers, $envVars),
        ];
        $networkLines = $this->buildAppTierNetworkLines($desc, $envVars);
        $cronVolumes = $this->buildAppTierVolumes($desc, $envVars, false);

        return [
            "  app_{$safeTier}:",
            $buildSpec,
            '    image: ammonly/app:' . $safeTier,
            "    container_name: ammonly_{$safeTier}",
            self::YAML_RESTART_UNLESS_STOPPED,
            '    read_only: true',
            "    cap_drop:\n      - ALL",
            "    security_opt:\n      - no-new-privileges:true",
            "    tmpfs:\n      - " . self::APP_TMP_TMPFS . "\n      - /var/run:rw,noexec,nosuid,size=16m",
            ...$this->buildAppTierVolumes($desc, $envVars, $blueprint->dockerPanelWritableCode),
            ...$envLines,
            ...$networkLines,
            "    depends_on:\n      db_mysql:\n        condition: service_healthy\n"
                . "      gotenberg:\n        condition: service_healthy",
            ...DockerComposeStackReconciler::buildCronSidecarServiceYamlLines(
                $safeTier, $cronVolumes, $envLines, $networkLines
            ),
        ];
    }

    /** @param array<string, string> $envVars @return list<string> */
    private function buildAppTierVolumes(
        DockerTierDescriptor $desc,
        array $envVars,
        bool $panelWritableCode,
    ): array {
        $tier = $desc->name;
        $lockSuffix = $desc->isPanel ? '' : ':ro';
        $lines = [
            self::YAML_VOLUMES,
            "      - vol_{$tier}_storage:/var/www/html/storage",
            "      - vol_maintenance_lock:/var/www/html/storage/maintenance-lock{$lockSuffix}",
            "      - vol_{$tier}_cluster:/var/www/html/storage/cluster",
            ...$this->renderSharedCodeMounts($tier, $panelWritableCode),
            "      - vol_{$tier}_settings:/var/www/html/config/settings:ro",
            '      - ./storage/topology.php:/var/www/html/storage/topology.php:ro',
        ];
        $cleanRoot = rtrim($this->rootDir, '/\\');
        if ($desc->mountsExtensions && is_dir($cleanRoot . '/extensions')) {
            $lines[] = '      - ./extensions:/var/www/html/extensions:ro';
        } elseif (!$desc->mountsExtensions) {
            foreach (['custom', 'release'] as $extZone) {
                $zonePath = $cleanRoot . '/extensions/' . $extZone;
                if (!is_link($zonePath) && is_dir($zonePath)) {
                    $lines[] = "      - ./extensions/{$extZone}:/var/www/html/extensions/{$extZone}:ro";
                }
            }
        }
        if ($desc->isPanel && trim($envVars['AMMONLY_PANEL_RO_MOUNT'] ?? '') !== '') {
            $lines[] = '      - ${AMMONLY_PANEL_RO_MOUNT}';
        }
        if ($desc->mountsExtensions && trim($envVars['AMMONLY_EXT_RO_MOUNT'] ?? '') !== '') {
            $lines[] = '      - ${AMMONLY_EXT_RO_MOUNT}';
        }

        return $lines;
    }

    /**
     * @param list<string> $allEnabledTiers @param array<string, string> $envVars @return list<string>
     */
    private function buildAppTierExtraEnvLines(
        DockerTierDescriptor $desc,
        array $allEnabledTiers,
        array $envVars,
    ): array {
        $lines = $this->buildSchemaAndExtensionEnvLines($desc, $envVars);
        $panelEnabled = false;
        foreach ($allEnabledTiers as $peerTier) {
            $peerDesc = $this->tierResolver->resolveOrFallback($peerTier);
            $panelEnabled = $panelEnabled || $peerDesc->isPanel;
            if ($desc->isPanel || $peerDesc->name === $desc->name || $peerDesc->isPanel) {
                $keyName = $peerDesc->tierKeyEnvKey();
                $lines[] = "      {$keyName}: \${{$keyName}:-}";
            }
            if ($desc->isPanel && !$peerDesc->isPanel) {
                $urlVar = $peerDesc->tierUrlEnvKey();
                $lines[] = "      {$urlVar}: \${{$urlVar}:-https://ingress/{$peerDesc->routeSegment}}";
            }
        }
        if (!$desc->isPanel && $panelEnabled) {
            $lines[] = '      AMMONLY_PANEL_URL: ${AMMONLY_PANEL_URL:-https://ingress/panel}';
        }

        return $lines;
    }

    /** @param array<string, string> $envVars @return list<string> */
    private function buildSchemaAndExtensionEnvLines(DockerTierDescriptor $desc, array $envVars): array
    {
        $lines = $desc->isPanel ? [
            '      SQL_PASS_SCHEMA_ADMIN: ${SQL_PASS_SCHEMA_ADMIN}',
            '      AMMONLY_DB_SCHEMA_PASS: ${SQL_PASS_SCHEMA_ADMIN}',
        ] : [];
        if (!$desc->mountsExtensions) {
            return $lines;
        }
        foreach (array_keys($envVars) as $key) {
            if (str_starts_with($key, 'AMMONLY_EXT_')) {
                $lines[] = "      {$key}: \${{$key}}";
            }
        }

        return $lines;
    }

    /** @return list<string> */
    private function renderSharedCodeMounts(string $tier, bool $panelWritableCode): array
    {
        $suffix = ($tier === 'panel' && $panelWritableCode) ? '' : ':ro';

        return array_map(
            static fn(string $dir): string => "      - ./{$dir}:/var/www/html/{$dir}{$suffix}",
            self::SHARED_CODE_DIRS
        );
    }

    /** @param array<string, string> $envVars @return list<string> */
    private function buildAppTierNetworkLines(DockerTierDescriptor $desc, array $envVars): array
    {
        $safeTier = DockerTierManifestResolver::assertSafeTierIdentifier($desc->name);
        $lines = [
            self::YAML_NETWORKS,
            '      - net_' . $safeTier,
            '      - net_pdf',
        ];
        if (($desc->isPanel && trim($envVars['AMMONLY_PANEL_EXTERNAL_NETWORK'] ?? '') !== '')
            || ($desc->mountsExtensions && trim($envVars['AMMONLY_EXT_EXTERNAL_NETWORK'] ?? '') !== '')) {
            $lines[] = '      - ext_source';
        }

        return $lines;
    }

    private function yamlQuote(string $value): string
    {
        $sanitized = str_replace(["\r", "\n", "\0"], '', $value);

        return "'" . str_replace("'", "''", $sanitized) . "'";
    }
}
