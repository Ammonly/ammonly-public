<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Orchestrator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Dto\InstallBlueprintDto;
use App\Core\Installer\Service\InstallerFileSystemHelper;

/**
 * Generates selective Docker Compose stacks (`docker-compose.generated.yml`),
 * Nginx TLS Ingress configs (`config/docker/nginx-gateway.generated.conf`), and `.env.docker`
 * strictly scoped to the tiers enabled on the target node.
 */
final readonly class DockerStackTemplateGenerator
{
    public const array TIER_ENV_KEYS = [
        'panel' => 'SQL_PASS_PANEL',
        'helpdesk' => 'SQL_PASS_HELPDESK',
        'crm' => 'SQL_PASS_CRM',
        'shop' => 'SQL_PASS_SHOP',
    ];
    public const string SCHEMA_ADMIN_ENV_KEY = 'SQL_PASS_SCHEMA_ADMIN';
    private const string YAML_RESTART_UNLESS_STOPPED = '    restart: unless-stopped';
    private const string YAML_VOLUMES = '    volumes:';
    private const string YAML_NETWORKS = '    networks:';

    /** @var list<string> Application code & runtime directories shared with host for Panel ZIP self-updates. */
    private const array SHARED_CODE_DIRS = ['bin', 'profiles', 'public', 'resources', 'runtime', 'src', 'vendor'];

    public function __construct(
        private string $rootDir,
        private DockerNginxConfigRenderer $nginxRenderer = new DockerNginxConfigRenderer(),
    ) {
    }

    /**
     * @param array<string, mixed>  $tlsMeta  Output from TlsCertificateProvisioner::provision().
     * @param array<string, string> $extraEnv Optional environment overrides (e.g. ingress binds or extension vars).
     * @return array{compose_path: string, nginx_path: string, env_path: string, env_vars: array<string, string>}
     */
    public function generate(InstallBlueprintDto $blueprint, array $tlsMeta, array $extraEnv = []): array
    {
        $root = rtrim($this->rootDir, '/\\');
        $envVars = $this->generateOrLoadDockerEnv($blueprint->enabledTiers, $extraEnv);
        $envPath = $root . '/.env.docker';
        $this->writeEnvFile($envPath, $envVars);

        $nginxPath = $root . '/config/docker/nginx-gateway.generated.conf';
        InstallerFileSystemHelper::writeFile($nginxPath, $this->nginxRenderer->render($blueprint, $tlsMeta), 0640);
        InstallerFileSystemHelper::ensureDirectory($root . '/storage/certbot', 0755);

        $composePath = $root . '/docker-compose.generated.yml';
        InstallerFileSystemHelper::writeFile(
            $composePath,
            $this->renderDockerCompose($blueprint, $tlsMeta, $envVars),
            0640
        );

        return [
            'compose_path' => $composePath,
            'nginx_path' => $nginxPath,
            'env_path' => $envPath,
            'env_vars' => $envVars,
        ];
    }

    /**
     * @param list<string>          $enabledTiers
     * @param array<string, string> $extraEnv
     * @return array<string, string>
     */
    private function generateOrLoadDockerEnv(array $enabledTiers, array $extraEnv = []): array
    {
        $existing = $this->readExistingEnv(rtrim($this->rootDir, '/\\') . '/.env.docker');
        $vars = [
            'MYSQL_ROOT_PASSWORD' => $existing['MYSQL_ROOT_PASSWORD'] ?? bin2hex(random_bytes(20)),
            self::SCHEMA_ADMIN_ENV_KEY => $existing[self::SCHEMA_ADMIN_ENV_KEY] ?? bin2hex(random_bytes(20)),
        ];
        foreach (self::TIER_ENV_KEYS as $envKey) {
            $vars[$envKey] = $existing[$envKey] ?? bin2hex(random_bytes(20));
        }
        foreach ($enabledTiers as $tier) {
            $keyUpper = 'AMMONLY_TIER_KEY_' . strtoupper($tier);
            $vars[$keyUpper] = $existing[$keyUpper] ?? bin2hex(random_bytes(32));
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
        return preg_match('/\AAMMONLY_(?:INGRESS_|PANEL_|EXT_)[A-Z0-9_]{1,48}\z/', $key) === 1;
    }

    /** @return array<string, string> */
    private function readExistingEnv(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $parsed = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($trimmed, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $trimmed, 2);
            $parsed[trim($k)] = trim($v);
        }

        return $parsed;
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

    /**
     * @param array<string, mixed>  $tlsMeta
     * @param array<string, string> $envVars
     */
    private function renderDockerCompose(InstallBlueprintDto $blueprint, array $tlsMeta, array $envVars): string
    {
        $tiers = $blueprint->enabledTiers;
        $extNet = trim($envVars['AMMONLY_PANEL_EXTERNAL_NETWORK'] ?? '');
        $lines = ['# Generated by Ammonly Console Installer — Selective Multi-Tier Stack', 'networks:'];
        foreach ($tiers as $tier) {
            $lines[] = "  net_{$tier}:\n    driver: bridge\n    name: ammonly_net_{$tier}";
        }
        if ($extNet !== '') {
            $lines[] = "  ext_source:\n    external: true\n    name: \${AMMONLY_PANEL_EXTERNAL_NETWORK}";
        }

        $lines[] = "\nvolumes:";
        foreach ($tiers as $tier) {
            $lines[] = "  vol_{$tier}_storage:\n    name: ammonly_vol_{$tier}_storage";
            $lines[] = "  vol_{$tier}_cluster:\n    name: ammonly_vol_{$tier}_cluster";
            $lines[] = "  vol_{$tier}_settings:\n    name: ammonly_vol_{$tier}_settings";
        }
        $lines[] = "  vol_mysql_data:\n    name: ammonly_vol_mysql_data\n\nservices:";
        $lines = array_merge($lines, $this->renderIngressAndDbServices($blueprint, $tlsMeta));
        foreach ($tiers as $tier) {
            $lines = array_merge($lines, $this->renderAppTierService($tier, $tiers, $blueprint->dbName, $envVars));
        }
        $lines = array_merge($lines, $this->renderGotenbergService($tiers));

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param array<string, mixed> $tlsMeta
     * @return list<string>
     */
    private function renderIngressAndDbServices(InstallBlueprintDto $blueprint, array $tlsMeta): array
    {
        $tiers = $blueprint->enabledTiers;
        $tlsMount = ($tlsMeta['mode'] ?? '') === InstallBlueprintDto::TLS_LETSENCRYPT
            ? '      - /etc/letsencrypt:/etc/letsencrypt:ro'
            : '      - ./storage/tls:/etc/ammonly/tls:ro';

        $out = [
            '  ingress:',
            '    image: nginx:1.30.7-alpine',
            '    container_name: ammonly_ingress',
            self::YAML_RESTART_UNLESS_STOPPED,
            "    ports:\n      - \"\${AMMONLY_INGRESS_HTTP_BIND:-80}:80\"\n"
                . "      - \"\${AMMONLY_INGRESS_HTTPS_BIND:-443}:443\"",
            self::YAML_VOLUMES,
            '      - ./config/docker/nginx-gateway.generated.conf:/etc/nginx/nginx.conf:ro',
            $tlsMount,
            '      - ./storage/certbot:/var/www/certbot:ro',
            '      - ./public:/var/www/html/public:ro',
            self::YAML_NETWORKS,
        ];
        foreach ($tiers as $tier) {
            $out[] = "      - net_{$tier}";
        }
        $out[] = '    depends_on:';
        foreach ($tiers as $tier) {
            $out[] = "      - app_{$tier}";
        }

        $out = array_merge($out, [
            '  db_mysql:',
            '    image: mariadb:12.3',
            '    container_name: ammonly_mysql',
            self::YAML_RESTART_UNLESS_STOPPED,
            "    security_opt:\n      - no-new-privileges:true",
            '    command:',
            '      - --character-set-server=utf8mb4',
            '      - --collation-server=utf8mb4_unicode_ci',
            '      - --innodb-snapshot-isolation=OFF',
            '      - --default-time-zone=Europe/Warsaw',
            '    environment:',
            '      MARIADB_AUTO_UPGRADE: "1"',
            '      MYSQL_ROOT_PASSWORD: ${MYSQL_ROOT_PASSWORD}',
            '      TZ: Europe/Warsaw',
            '    healthcheck:',
            '      test: ["CMD-SHELL", '
                . '"MYSQL_PWD=$$MYSQL_ROOT_PASSWORD mariadb-admin ping -h 127.0.0.1 -uroot --silent"]',
            '      interval: 3s',
            '      timeout: 3s',
            '      retries: 20',
            self::YAML_VOLUMES,
            '      - vol_mysql_data:/var/lib/mysql',
            '      - ./config/docker/mysql-charset.cnf:/etc/mysql/conf.d/charset.cnf:ro',
            self::YAML_NETWORKS,
        ]);
        foreach ($tiers as $tier) {
            $out[] = "      - net_{$tier}";
        }

        return $out;
    }

    /**
     * @param list<string>          $allEnabledTiers
     * @param array<string, string> $envVars
     * @return list<string>
     */
    private function renderAppTierService(string $tier, array $allEnabledTiers, string $dbName, array $envVars): array
    {
        $passVar = self::TIER_ENV_KEYS[$tier] ?? ('SQL_PASS_' . strtoupper($tier));

        return [
            "  app_{$tier}:",
            "    build:\n      context: .\n      target: {$tier}",
            '    image: ammonly/app:' . $tier,
            "    container_name: ammonly_{$tier}",
            self::YAML_RESTART_UNLESS_STOPPED,
            '    read_only: true',
            "    cap_drop:\n      - ALL",
            "    security_opt:\n      - no-new-privileges:true",
            "    tmpfs:\n      - /tmp:rw,noexec,nosuid,size=64m\n      - /var/run:rw,noexec,nosuid,size=16m",
            ...$this->buildAppTierVolumes($tier, $envVars),
            '    environment:',
            '      AMMONLY_APP_PROFILE: ' . $this->yamlQuote($tier),
            '      TZ: Europe/Warsaw',
            '      DB_HOST: db_mysql',
            '      DB_NAME: ' . $this->yamlQuote($dbName),
            '      DB_USER: ' . $this->yamlQuote('usr_' . $tier),
            "      DB_PASS: \${{$passVar}}",
            "      {$passVar}: \${{$passVar}}",
            '      PDF_RENDERER_URL: http://gotenberg:3000',
            ...$this->buildAppTierExtraEnvLines($tier, $allEnabledTiers, $envVars),
            ...$this->buildAppTierNetworkLines($tier, $allEnabledTiers, $envVars),
            "    depends_on:\n      db_mysql:\n        condition: service_healthy\n"
                . "      gotenberg:\n        condition: service_started",
        ];
    }

    /**
     * @param array<string, string> $envVars
     * @return list<string>
     */
    private function buildAppTierVolumes(string $tier, array $envVars): array
    {
        $lines = [
            self::YAML_VOLUMES,
            "      - vol_{$tier}_storage:/var/www/html/storage",
            "      - vol_{$tier}_cluster:/var/www/html/storage/cluster",
            "      - vol_{$tier}_settings:/var/www/html/config/settings",
            '      - ./storage/topology.php:/var/www/html/storage/topology.php:ro',
            ...$this->renderSharedCodeMounts($tier),
        ];
        if ($tier !== 'shop' && is_dir(rtrim($this->rootDir, '/\\') . '/extensions')) {
            $lines[] = '      - ./extensions:/var/www/html/extensions:ro';
        }
        if ($tier === 'panel' && trim($envVars['AMMONLY_PANEL_RO_MOUNT'] ?? '') !== '') {
            $lines[] = '      - ${AMMONLY_PANEL_RO_MOUNT}';
        }

        return $lines;
    }

    /**
     * @param list<string> $allEnabledTiers @param array<string, string> $envVars @return list<string>
     */
    private function buildAppTierExtraEnvLines(string $tier, array $allEnabledTiers, array $envVars): array
    {
        $lines = $tier === 'panel' ? [
            '      SQL_PASS_SCHEMA_ADMIN: ${SQL_PASS_SCHEMA_ADMIN}',
            '      AMMONLY_DB_SCHEMA_PASS: ${SQL_PASS_SCHEMA_ADMIN}',
        ] : [];
        foreach ($this->extractExtensionRuntimeEnvKeys($tier, $envVars) as $extKey) {
            $lines[] = "      {$extKey}: \${{$extKey}}";
        }
        foreach ($allEnabledTiers as $peerTier) {
            if ($tier === 'panel' || $peerTier === $tier || $peerTier === 'panel') {
                $keyName = 'AMMONLY_TIER_KEY_' . strtoupper($peerTier);
                $lines[] = "      {$keyName}: \${{$keyName}:-}";
            }
            if ($tier === 'panel' && $peerTier !== 'panel') {
                $urlVar = 'AMMONLY_' . strtoupper($peerTier) . '_URL';
                $lines[] = "      {$urlVar}: \${{$urlVar}:-https://ingress/{$peerTier}}";
            }
        }
        if ($tier !== 'panel' && in_array('panel', $allEnabledTiers, true)) {
            $lines[] = '      AMMONLY_PANEL_URL: ${AMMONLY_PANEL_URL:-https://ingress/panel}';
        }

        return $lines;
    }

    /**
     * @param list<string> $allEnabledTiers @param array<string, string> $envVars @return list<string>
     */
    private function buildAppTierNetworkLines(string $tier, array $allEnabledTiers, array $envVars): array
    {
        $lines = [self::YAML_NETWORKS];
        foreach ($tier === 'panel' ? $allEnabledTiers : [$tier] as $netTier) {
            $lines[] = "      - net_{$netTier}";
        }
        if ($tier === 'panel' && trim($envVars['AMMONLY_PANEL_EXTERNAL_NETWORK'] ?? '') !== '') {
            $lines[] = '      - ext_source';
        }

        return $lines;
    }

    /** @param array<string, string> $envVars @return list<string> */
    private function extractExtensionRuntimeEnvKeys(string $tier, array $envVars): array
    {
        if ($tier === 'shop') {
            return [];
        }
        return array_values(array_filter(
            array_keys($envVars),
            static fn(string $k): bool => str_starts_with($k, 'AMMONLY_EXT_')
        ));
    }

    /** @return list<string> */
    private function renderSharedCodeMounts(string $tier): array
    {
        $suffix = $tier === 'panel' ? '' : ':ro';
        return array_map(
            static fn(string $dir): string => "      - ./{$dir}:/var/www/html/{$dir}{$suffix}",
            self::SHARED_CODE_DIRS
        );
    }

    /** @param list<string> $enabledTiers @return list<string> */
    private function renderGotenbergService(array $enabledTiers): array
    {
        $out = [
            '  gotenberg:',
            '    image: gotenberg/gotenberg:8',
            '    container_name: ammonly_gotenberg',
            self::YAML_RESTART_UNLESS_STOPPED,
            '    command:',
            '      - "gotenberg"',
            '      - "--chromium-disable-javascript=true"',
            '      - "--chromium-host-resolver-rules=MAP * ~NOTFOUND"',
            '      - "--chromium-deny-list=^file:(?!///tmp/).*"',
            self::YAML_NETWORKS,
        ];
        foreach ($enabledTiers as $tier) {
            $out[] = "      - net_{$tier}";
        }

        return $out;
    }

    private function yamlQuote(string $value): string
    {
        $sanitized = str_replace(["\r", "\n", "\0"], '', $value);

        return "'" . str_replace("'", "''", $sanitized) . "'";
    }
}
