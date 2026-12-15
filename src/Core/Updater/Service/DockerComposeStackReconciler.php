<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Dto\InstallBlueprintDto;
use App\Core\Installer\Service\TopologyManifestWriter;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;

/**
 * Non-destructively reconciles `docker-compose.generated.yml` during platform upgrades (`PostUpdateFinalizerService`)
 * so sidecar image pins (`nginx`, `gotenberg`, `mariadb`) and required runtime `tmpfs` mounts stay aligned with
 * `DockerStackTemplateGenerator` while preserving custom operator environment variables, ports, and volume mounts.
 */
final readonly class DockerComposeStackReconciler
{
    public const string RELATIVE_COMPOSE_PATH = '/docker-compose.generated.yml';
    public const string INGRESS_IMAGE = 'nginx:1.30.9-alpine';
    public const string MARIADB_IMAGE = 'mariadb:12.3.4';
    public const string GOTENBERG_IMAGE = 'gotenberg/gotenberg:9.13.1';
    public const string CERTBOT_IMAGE = 'certbot/certbot:v5.11.0';
    public const string APP_TMP_TMPFS = '/tmp:rw,noexec,nosuid,size=128m';
    public const string GOTENBERG_ALLOW_LIST_FLAG =
        '--chromium-allow-list=^file:///tmp/.*|^data:image/(?:png|jpeg|jpg|gif|webp);base64,';
    public const string GOTENBERG_DENY_LIST_FLAG = '--chromium-deny-list=^file:(?!///tmp/).*';
    private const string GOTENBERG_HOME_TMPFS = '/home/gotenberg:rw,noexec,nosuid,size=64m,uid=1001,gid=1001';

    /** @return list<string> */
    public static function buildPdfNetworkYamlLines(): array
    {
        return [
            "  net_pdf:\n    driver: bridge\n    internal: true\n    name: ammonly_net_pdf",
        ];
    }

    public static function resolveImageReference(string $baseImage, ?string $sha256Digest = null): string
    {
        $digest = $sha256Digest !== null ? strtolower(trim($sha256Digest)) : '';
        if ($digest === '') {
            return $baseImage;
        }
        if (preg_match('/\Asha256:[a-f0-9]{64}\z/', $digest) !== 1) {
            throw new \InvalidArgumentException(sprintf("Invalid Docker image SHA-256 digest '%s'.", $sha256Digest));
        }

        return $baseImage . '@' . $digest;
    }

    /** @return list<string> */
    public static function buildGotenbergServiceYamlLines(?string $gotenbergImage = null): array
    {
        return [
            '  gotenberg:',
            '    image: ' . ($gotenbergImage ?? self::GOTENBERG_IMAGE),
            '    container_name: ammonly_gotenberg',
            '    restart: unless-stopped',
            '    read_only: true',
            "    cap_drop:\n      - ALL",
            "    security_opt:\n      - no-new-privileges:true",
            "    tmpfs:\n      - " . self::APP_TMP_TMPFS . "\n      - " . self::GOTENBERG_HOME_TMPFS,
            "    command:\n      - \"gotenberg\"\n      - \"--chromium-disable-javascript=true\"\n"
                . "      - \"--chromium-host-resolver-rules=MAP * ~NOTFOUND\"\n"
                . '      - "' . self::GOTENBERG_ALLOW_LIST_FLAG . "\"\n"
                . '      - "' . self::GOTENBERG_DENY_LIST_FLAG . '"',
            "    environment:\n      TZ: Europe/Warsaw",
            "    healthcheck:\n      test: [\"CMD-SHELL\", "
                . "\"curl -fsS http://127.0.0.1:3000/health >/dev/null || exit 1\"]\n"
                . "      interval: 15s\n      timeout: 5s\n      retries: 5",
            "    deploy:\n      resources:\n        limits:\n          cpus: \"1.0\"\n          memory: 1G",
            "    networks:\n      - net_pdf",
        ];
    }

    /**
     * Builds a Zero-Trust `cron_<tier>` sidecar service executing `bin/cron --tier=<tier>` every 60s.
     *
     * @param list<string> $volumeLines
     * @param list<string> $envLines
     * @param list<string> $networkLines
     * @return list<string>
     */
    public static function buildCronSidecarServiceYamlLines(
        string $safeTier,
        array $volumeLines,
        array $envLines,
        array $networkLines,
    ): array {
        $loopCmd = sprintf(
            "trap 'exit 0' TERM INT; while true; do php /var/www/html/bin/cron --tier=%s || true; "
            . 'sleep 60 & wait $!; done',
            $safeTier
        );

        return [
            "  cron_{$safeTier}:",
            '    image: ammonly/app:' . $safeTier,
            "    container_name: ammonly_cron_{$safeTier}",
            '    restart: unless-stopped',
            '    read_only: true',
            "    cap_drop:\n      - ALL",
            "    security_opt:\n      - no-new-privileges:true",
            "    tmpfs:\n      - " . self::APP_TMP_TMPFS . "\n      - /var/run:rw,noexec,nosuid,size=16m",
            "    command:\n      - sh\n      - -c\n      - \"" . $loopCmd . '"',
            ...$volumeLines,
            ...$envLines,
            ...$networkLines,
            "    depends_on:\n      db_mysql:\n        condition: service_healthy",
        ];
    }

    public static function reconcile(string $projectRoot): bool
    {
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $topology = TopologyManifestWriter::load($root);
        $isNative = is_array($topology) && ($topology['runtime'] ?? InstallBlueprintDto::RUNTIME_DOCKER) === 'native';
        $composePath = $root . self::RELATIVE_COMPOSE_PATH;
        $existing = $isNative ? null : self::readWritableComposeFile($composePath);
        if ($existing === null) {
            return false;
        }

        $updated = self::reconcileComposeYaml($existing);

        return $updated !== $existing && SafeDirectory::writeFileAtomically($composePath, $updated, 0640, 0750);
    }

    public static function reconcileComposeYaml(string $yaml): string
    {
        $normalized = str_replace("\r\n", "\n", $yaml);
        $lines = explode("\n", $normalized);
        $currentService = '';
        $serviceReadOnly = [];
        $serviceHasHomeTmpfs = [];

        foreach ($lines as $idx => $line) {
            if (preg_match('/^  ([a-z0-9_]+):\s*$/', $line, $m) === 1) {
                $currentService = $m[1];
                continue;
            }
            if (preg_match('/^\S/', $line) === 1 && !str_starts_with($line, '#')) {
                $currentService = '';
                continue;
            }
            if ($currentService === '') {
                continue;
            }
            if (preg_match('/^\s{4}read_only:\s*true\s*$/', $line) === 1) {
                $serviceReadOnly[$currentService] = true;
            }
            if (str_contains($line, '/home/gotenberg:')) {
                $serviceHasHomeTmpfs[$currentService] = true;
            }
            $lines[$idx] = self::reconcileServiceLine($currentService, $line);
        }

        if (($serviceReadOnly['gotenberg'] ?? false) && !($serviceHasHomeTmpfs['gotenberg'] ?? false)) {
            $lines = self::injectGotenbergHomeTmpfs($lines);
        }

        $reconciled = implode("\n", $lines);

        return str_contains($yaml, "\r\n") ? str_replace("\n", "\r\n", $reconciled) : $reconciled;
    }

    private static function reconcileServiceLine(string $service, string $line): string
    {
        $rules = [
            ['ingress', '/^(\s{4}image:\s*)nginx:(?![^\s#]*@sha256:)[^\s#]+(.*)$/', self::INGRESS_IMAGE],
            [
                'gotenberg',
                '/^(\s{4}image:\s*)gotenberg\/gotenberg:(?![^\s#]*@sha256:)[^\s#]+(.*)$/',
                self::GOTENBERG_IMAGE,
            ],
            ['db_mysql', '/^(\s{4}image:\s*)mariadb:12\.(?![^\s#]*@sha256:)[^\s#]+(.*)$/', self::MARIADB_IMAGE],
            [
                'gotenberg',
                '/^(\s{6}-\s*")--chromium-allow-list=[^"]+(".*)$/',
                self::GOTENBERG_ALLOW_LIST_FLAG,
            ],
            [
                'gotenberg',
                '/^(\s{6}-\s*")--chromium-deny-list=[^"]+(".*)$/',
                self::GOTENBERG_DENY_LIST_FLAG,
            ],
        ];
        foreach ($rules as [$targetSvc, $rx, $replacement]) {
            if ($service === $targetSvc && preg_match($rx, $line, $m) === 1) {
                return $m[1] . $replacement . $m[2];
            }
        }
        if (str_starts_with($service, 'app_')
            && preg_match('/^(\s{6}-\s*)\/tmp:rw,noexec,nosuid,size=64m(\s*)$/', $line, $m) === 1) {
            return $m[1] . self::APP_TMP_TMPFS . $m[2];
        }

        return $line;
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private static function injectGotenbergHomeTmpfs(array $lines): array
    {
        $out = [];
        $inGotenberg = false;
        $injected = false;

        foreach ($lines as $line) {
            $out[] = $line;
            if (preg_match('/^  ([a-z0-9_]+):\s*$/', $line, $m) === 1) {
                $inGotenberg = $m[1] === 'gotenberg';
                continue;
            }
            if ($inGotenberg && !$injected && preg_match('/^(\s{6}-\s*)\/tmp:[^\s#]+/', $line, $m) === 1) {
                $out[] = $m[1] . self::GOTENBERG_HOME_TMPFS;
                $injected = true;
            }
        }

        return $out;
    }

    private static function readWritableComposeFile(string $composePath): ?string
    {
        $isWritable = !is_link($composePath)
            && is_file($composePath)
            && is_readable($composePath)
            && is_writable($composePath);
        if (!$isWritable) {
            return null;
        }
        $existing = file_get_contents($composePath);

        return is_string($existing) && trim($existing) !== '' ? $existing : null;
    }
}
