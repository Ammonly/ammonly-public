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
    public const string MAINTENANCE_LOCK_CONTAINER_DIR = '/var/www/html/storage/maintenance-lock';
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
            "    environment:\n      TZ: UTC",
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
        $waitCmd = $safeTier === 'panel'
            ? '(php /var/www/html/bin/yii sync:panel-watch-outbox --duration=55 --interval-ms=1200 || sleep 5)'
                . ' & wait $!'
            : 'sleep 60 & wait $!';
        $loopCmd = sprintf(
            "trap 'exit 0' TERM INT; while true; do php /var/www/html/bin/cron --tier=%s || true; %s; done",
            $safeTier,
            $waitCmd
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
            "    healthcheck:\n      disable: true",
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
        $lines = self::reconcileServices(explode("\n", $normalized));
        $lines = self::ensureTopLevelMaintenanceLockVolume($lines);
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
            ['gotenberg', '/^(\s{6}-\s*")--chromium-allow-list=[^"]+(".*)$/', self::GOTENBERG_ALLOW_LIST_FLAG],
            ['gotenberg', '/^(\s{6}-\s*")--chromium-deny-list=[^"]+(".*)$/', self::GOTENBERG_DENY_LIST_FLAG],
        ];
        foreach ($rules as [$targetSvc, $rx, $replacement]) {
            if ($service === $targetSvc && preg_match($rx, $line, $m) === 1) {
                return $m[1] . $replacement . $m[2];
            }
        }
        if (!self::isTierRuntimeService($service)) {
            return $line;
        }
        if (preg_match('/^(\s{6}-\s*)\/tmp:rw,noexec,nosuid,size=64m(\s*)$/', $line, $m) === 1) {
            $line = $m[1] . self::APP_TMP_TMPFS . $m[2];
        }
        $settingsRx = '/^(\s{6}-\s*vol_[a-z0-9_-]+_settings:\/var\/www\/html\/config\/settings)(?::rw)?(\s*(?:#.*)?)$/';

        return preg_match($settingsRx, $line, $m) === 1 ? ($m[1] . ':ro' . $m[2]) : $line;
    }

    private static function isTierRuntimeService(string $service): bool
    {
        return preg_match('/^(?:app|cron)_[a-z0-9_-]+$/', $service) === 1;
    }

    /** @param list<string> $lines @return list<string> */
    private static function reconcileServices(array $lines): array
    {
        $out = [];
        $section = '';
        $activeSvc = '';
        /** @var list<string> $svcBlock */
        $svcBlock = [];

        foreach ($lines as $line) {
            if (preg_match('/^([a-zA-Z0-9_-]+):\s*(?:#.*)?$/', $line, $top) === 1) {
                $out = [...$out, ...self::renderReconciledServiceBlock($activeSvc, $svcBlock)];
                $activeSvc = '';
                $svcBlock = [];
                $section = $top[1];
                $out[] = $line;
                continue;
            }
            if ($section === 'services' && preg_match('/^  ([a-z0-9_-]+):\s*(?:#.*)?$/', $line, $m) === 1) {
                $out = [...$out, ...self::renderReconciledServiceBlock($activeSvc, $svcBlock)];
                $activeSvc = $m[1];
                $svcBlock = [$line];
                continue;
            }
            if ($activeSvc !== '') {
                $svcBlock[] = self::reconcileServiceLine($activeSvc, $line);
            } else {
                $out[] = $line;
            }
        }

        return [...$out, ...self::renderReconciledServiceBlock($activeSvc, $svcBlock)];
    }

    /** @param list<string> $svcBlock @return list<string> */
    private static function renderReconciledServiceBlock(string $activeSvc, array $svcBlock): array
    {
        if ($activeSvc === '' || $svcBlock === []) {
            return [];
        }
        /** @var list<string> $trailing */
        $trailing = [];
        while ($svcBlock !== [] && trim((string) end($svcBlock)) === '') {
            array_unshift($trailing, (string) array_pop($svcBlock));
        }
        if ($activeSvc === 'gotenberg') {
            $svcBlock = self::ensureGotenbergHomeTmpfs($svcBlock);
        } elseif (self::isTierRuntimeService($activeSvc)) {
            $svcBlock = self::ensureServiceMaintenanceLockVolume($activeSvc, $svcBlock);
            $svcBlock = self::ensureServiceMaintenanceLockEnv($svcBlock);
            if (str_starts_with($activeSvc, 'cron_')) {
                $svcBlock = self::ensureCronHealthcheckDisabled($svcBlock);
            }
        }

        return [...$svcBlock, ...$trailing];
    }

    /** @param list<string> $block @return list<string> */
    private static function ensureGotenbergHomeTmpfs(array $block): array
    {
        $isReadOnly = array_any(
            $block,
            static fn(string $l): bool => preg_match('/^\s{4}read_only:\s*true\s*$/', $l) === 1
        );
        $hasHome = array_any($block, static fn(string $l): bool => str_contains($l, '/home/gotenberg:'));
        if (!$isReadOnly || $hasHome) {
            return $block;
        }
        foreach ($block as $idx => $line) {
            if (preg_match('/^(\s{6}-\s*)\/tmp:[^\s#]+/', $line, $m) === 1) {
                array_splice($block, $idx + 1, 0, [$m[1] . self::GOTENBERG_HOME_TMPFS]);
                break;
            }
        }

        return $block;
    }

    /** @param list<string> $block @return list<string> */
    private static function ensureCronHealthcheckDisabled(array $block): array
    {
        if (self::findLineIndex($block, '/^\s{4}healthcheck:\s*(?:#.*)?$/') !== null) {
            return $block;
        }
        $insertAt = self::findLineIndex($block, '/^\s{4}(?:volumes|environment|networks|depends_on):\s*$/')
            ?? count($block);
        array_splice($block, $insertAt, 0, ['    healthcheck:', '      disable: true']);

        return $block;
    }

    /** @param list<string> $block @return list<string> */
    private static function ensureServiceMaintenanceLockVolume(string $service, array $block): array
    {
        $hasLockMount = array_any(
            $block,
            static fn(string $l): bool => str_contains($l, self::MAINTENANCE_LOCK_CONTAINER_DIR)
                || str_contains($l, 'vol_maintenance_lock:')
        );
        if ($hasLockMount) {
            return $block;
        }
        $suffix = ($service === 'app_panel' || $service === 'cron_panel') ? '' : ':ro';
        $mountLine = '      - vol_maintenance_lock:' . self::MAINTENANCE_LOCK_CONTAINER_DIR . $suffix;
        $volIdx = self::findLineIndex($block, '/^\s{4}volumes:\s*$/');
        $storageIdx = self::findLineIndex($block, '/^\s{6}-\s*vol_[a-z0-9_-]+_storage:\/var\/www\/html\/storage\b/');
        if ($storageIdx !== null || $volIdx !== null) {
            array_splice($block, ($storageIdx ?? $volIdx) + 1, 0, [$mountLine]);
        } else {
            $afterRx = '/^\s{4}(?:environment|networks|depends_on):\s*$/';
            $insertAt = self::findLineIndex($block, $afterRx) ?? count($block);
            array_splice($block, $insertAt, 0, ['    volumes:', $mountLine]);
        }

        return $block;
    }

    /** @param list<string> $block @return list<string> */
    private static function ensureServiceMaintenanceLockEnv(array $block): array
    {
        if (array_any($block, static fn(string $l): bool => str_contains($l, 'AMMONLY_MAINTENANCE_LOCK_DIR'))) {
            return $block;
        }
        $envIdx = self::findLineIndex($block, '/^\s{4}environment:\s*$/');
        if ($envIdx !== null) {
            $isList = str_starts_with($block[$envIdx + 1] ?? '', '      - ');
            $envLine = ($isList ? '      - AMMONLY_MAINTENANCE_LOCK_DIR=' : '      AMMONLY_MAINTENANCE_LOCK_DIR: ')
                . self::MAINTENANCE_LOCK_CONTAINER_DIR;
            array_splice($block, $envIdx + 1, 0, [$envLine]);
        } else {
            $insertAt = self::findLineIndex($block, '/^\s{4}(?:networks|depends_on):\s*$/') ?? count($block);
            array_splice($block, $insertAt, 0, [
                '    environment:',
                '      AMMONLY_MAINTENANCE_LOCK_DIR: ' . self::MAINTENANCE_LOCK_CONTAINER_DIR,
            ]);
        }

        return $block;
    }

    /** @param list<string> $lines */
    private static function findLineIndex(array $lines, string $regex): ?int
    {
        foreach ($lines as $idx => $line) {
            if (preg_match($regex, $line) === 1) {
                return $idx;
            }
        }

        return null;
    }

    /** @param list<string> $lines @return list<string> */
    private static function ensureTopLevelMaintenanceLockVolume(array $lines): array
    {
        $usesLockVol = array_any($lines, static fn(string $l): bool => str_contains($l, 'vol_maintenance_lock:'));
        $declaresLockVol = self::findLineIndex($lines, '/^  vol_maintenance_lock:\s*$/') !== null;
        if (!$usesLockVol || $declaresLockVol) {
            return $lines;
        }
        $volIdx = self::findLineIndex($lines, '/^volumes:\s*$/');
        if ($volIdx !== null) {
            array_splice($lines, $volIdx + 1, 0, [
                '  vol_maintenance_lock:',
                '    name: ammonly_vol_maintenance_lock',
            ]);
        } else {
            $svcIdx = self::findLineIndex($lines, '/^services:\s*$/') ?? 0;
            array_splice($lines, $svcIdx, 0, [
                'volumes:',
                '  vol_maintenance_lock:',
                '    name: ammonly_vol_maintenance_lock',
                '',
            ]);
        }

        return $lines;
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
