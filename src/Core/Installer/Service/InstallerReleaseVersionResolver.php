<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Updater\Domain\Repository\SystemVersionRepositoryInterface;
use App\Core\Updater\Infrastructure\Repository\SqlSystemVersionRepository;
use Exception;
use PDO;

/**
 * Resolves the initial package version and checksum during `bin/install` before seeding `{prefix}core_system_version`.
 *
 * Runtime system version is NEVER stored in flat `VERSION` or `installed.php` files; after installation,
 * `{prefix}core_system_version` in the database serves as the sole Single Source of Truth.
 *
 * @package App\Core\Installer\Service
 */
final readonly class InstallerReleaseVersionResolver
{
    public const string DEFAULT_VERSION = SystemVersionRepositoryInterface::INITIAL_BASELINE_VERSION;

    private const string MANIFEST_REL_PATH = '/manifest.json';
    private const string SAFE_VERSION_REGEX = '/\A\d+\.\d+\.\d+(?:-[\w.-]+)?\z/';

    /**
     * Resolves the release version from `$rootDir/manifest.json` (when installing from a release archive)
     * or falls back to the initial system baseline `'0.0.1'`.
     */
    public static function resolveVersion(string $rootDir): string
    {
        $root = rtrim($rootDir, '/\\');

        return self::readVersionFromManifest($root . self::MANIFEST_REL_PATH) ?? self::DEFAULT_VERSION;
    }

    /**
     * Resolves the initial epoch from `$rootDir/manifest.json` or falls back to `1`.
     */
    public static function resolveEpoch(string $rootDir): int
    {
        $path = rtrim($rootDir, '/\\') . self::MANIFEST_REL_PATH;
        if (!is_file($path) || !is_readable($path)) {
            return 1;
        }
        $raw = (string) file_get_contents($path);
        $decoded = json_validate($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) && isset($decoded['epoch']) && is_numeric($decoded['epoch'])
            ? max(1, (int) $decoded['epoch'])
            : 1;
    }

    private static function readVersionFromManifest(string $path): ?string
    {
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $raw = (string) file_get_contents($path);
        $decoded = json_validate($raw) ? json_decode($raw, true) : null;
        $ver = is_array($decoded) && is_string($decoded['version'] ?? null)
            ? ltrim(trim($decoded['version']), 'vV')
            : '';

        return preg_match(self::SAFE_VERSION_REGEX, $ver) === 1 ? $ver : null;
    }

    /**
     * Computes a deterministic SHA-256 package checksum for `{prefix}core_system_version`.
     */
    public static function resolvePackageChecksum(string $rootDir, string $profile, ?string $version = null): string
    {
        $resolvedVersion = $version ?? self::resolveVersion($rootDir);
        $manifestPath = rtrim($rootDir, '/\\') . self::MANIFEST_REL_PATH;
        if (is_file($manifestPath) && is_readable($manifestPath)) {
            $rawManifest = (string) file_get_contents($manifestPath);
            if ($rawManifest !== '') {
                return hash('sha256', $rawManifest . ':' . $profile);
            }
        }

        return hash('sha256', 'ammonly-v' . $resolvedVersion . '-' . $profile);
    }

    /**
     * Seeds the initial installation record (`0.0.1`) into `{prefix}core_system_version` when empty.
     */
    public static function seedInitialVersionIfAbsent(
        PDO $pdo,
        string $rootDir,
        string $prefix,
        string $profile,
    ): void {
        self::persistBaselineManifestIfPresent($rootDir, $profile);
        $versionTable = "{$prefix}core_system_version";
        if (!SqlIdentifierValidator::isValid($versionTable)) {
            return;
        }

        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $hasTable = self::tableExists($pdo, $driver, $versionTable);
            if (!$hasTable) {
                return;
            }

            $versionRepo = new SqlSystemVersionRepository($pdo, $prefix);
            if ($versionRepo->findLatestInstalled() !== null) {
                return;
            }

            $relVer = self::resolveVersion($rootDir);
            $versionRepo->recordEntry([
                'version'          => $relVer,
                'from_version'     => null,
                'epoch'            => self::resolveEpoch($rootDir),
                'operation_type'   => 'initial_install',
                'status'           => 'installed',
                'profile'          => $profile,
                'package_checksum' => self::resolvePackageChecksum($rootDir, $profile, $relVer),
                'applied_by'       => 'bin/install',
                'execution_log'    => [[
                    'step'      => 'initial_install',
                    'message'   => sprintf('Initial system installation completed (v%s).', $relVer),
                    'timestamp' => date('c'),
                ]],
            ]);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    private static function tableExists(PDO $pdo, string $driver, string $table): bool
    {
        if ($driver === 'sqlite') {
            $stmt = $pdo->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name = :t LIMIT 1");
            $stmt->execute([':t' => $table]);

            return $stmt->fetchColumn() !== false;
        }

        $check = $pdo->query("SHOW TABLES LIKE '{$table}'");
        $exists = $check !== false && $check->fetch() !== false;
        if ($check !== false) {
            $check->closeCursor();
        }

        return $exists;
    }

    /**
     * Copies root `manifest.json` into `storage/updates/installed_manifest_{profile}.json` during installation
     * so subsequent `0.0.1 -> 0.0.2` updates can compute and prune orphaned files accurately.
     */
    public static function persistBaselineManifestIfPresent(string $rootDir, string $profile): void
    {
        $root = rtrim($rootDir, '/\\');
        $manifestSrc = $root . self::MANIFEST_REL_PATH;
        if (is_link($manifestSrc) || !is_file($manifestSrc) || !is_readable($manifestSrc)) {
            return;
        }
        $safeProfile = (string) preg_replace('/[^a-z0-9_-]/', '', strtolower(trim($profile)));
        if ($safeProfile === '') {
            return;
        }
        $updatesDir = $root . '/storage/updates';
        if (!is_dir($updatesDir)) {
            @mkdir($updatesDir, 0750, true);
        }
        if (!is_dir($updatesDir) || is_link($updatesDir) || !is_writable($updatesDir)) {
            return;
        }
        $tierDest = $updatesDir . '/installed_manifest_' . $safeProfile . '.json';
        if (!is_file($tierDest)) {
            @copy($manifestSrc, $tierDest);
        }
        $defaultDest = $updatesDir . '/installed_manifest.json';
        if (!is_file($defaultDest)) {
            @copy($manifestSrc, $defaultDest);
        }
    }
}
