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
    public const string INGRESS_IMAGE = 'nginx:1.30.8-alpine';
    public const string MARIADB_IMAGE = 'mariadb:12.3';
    public const string GOTENBERG_IMAGE = 'gotenberg/gotenberg:9.12';
    public const string APP_TMP_TMPFS = '/tmp:rw,noexec,nosuid,size=128m';
    private const string GOTENBERG_HOME_TMPFS = '/home/gotenberg:rw,noexec,nosuid,size=64m,uid=1001,gid=1001';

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
            ['ingress', '/^(\s{4}image:\s*)nginx:[^\s#]+(.*)$/', self::INGRESS_IMAGE],
            ['gotenberg', '/^(\s{4}image:\s*)gotenberg\/gotenberg:[^\s#]+(.*)$/', self::GOTENBERG_IMAGE],
            ['db_mysql', '/^(\s{4}image:\s*)mariadb:12\.[^\s#]+(.*)$/', self::MARIADB_IMAGE],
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
