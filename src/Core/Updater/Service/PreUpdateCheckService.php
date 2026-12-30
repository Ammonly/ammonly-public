<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Exception\UpdaterException;
use PDO;
use RuntimeException;
use Yiisoft\Files\FileHelper;

/**
 * Performs pre-update environment readiness audits and anti-downgrade version validation.
 *
 * Verifies PHP version, mandatory extensions, directory writability (`storage/*`, `src/`, `public/`),
 * and available disk space prior to extracting or applying an in-place platform update package.
 *
 * @package App\Core\Updater\Service
 */
final class PreUpdateCheckService
{
    /** @var list<string> */
    private const array DEFAULT_REQUIRED_EXTENSIONS = [
        'pdo',
        'pdo_mysql',
        'json',
        'mbstring',
        'openssl',
        'sodium',
        'zip',
    ];

    /** @var list<string> Mutable runtime directories ensured before update staging. */
    private const array MUTABLE_STORAGE_DIRS = ['storage/updates', 'storage/backups', 'storage/cache'];

    /** @var list<string> Code and asset directories that must be writable for in-place self-update. */
    private const array IN_PLACE_CODE_DIRS = ['src', 'public'];

    /** @var list<string> Optional existing root directories verified writable when present on disk. */
    private const array OPTIONAL_EXISTING_CODE_DIRS = ['bin', 'config', 'profiles', 'resources', 'vendor'];

    public function __construct(
        private readonly string $projectRoot,
        private readonly string $minPhpVersion = '8.6.0',
        private readonly array $requiredExtensions = self::DEFAULT_REQUIRED_EXTENSIONS,
        private readonly int $minFreeDiskBytes = 52428800,
        private readonly ?PDO $pdo = null,
        private readonly int $archiveSizeBytes = 0,
    ) {
    }

    /**
     * Computes dynamic required free disk space (`max(50 MiB, 2.5 * uncompressed + 2 * zip + 50 MiB)`).
     */
    public static function computeRequiredDiskBytes(int $zipSizeBytes, int $uncompressedBytes): int
    {
        $safeZip = max(0, $zipSizeBytes);
        $safeUncompressed = max(0, $uncompressedBytes);

        return max(52_428_800, (int) round($safeUncompressed * 2.5) + ($safeZip * 2) + 52_428_800);
    }

    public function withMinFreeDiskBytes(int $bytes): self
    {
        return new self($this->projectRoot, $this->minPhpVersion, $this->requiredExtensions, max(0, $bytes));
    }

    /** @param list<string> $relativePaths */
    public static function areTargetPathsWritable(string $projectRoot, array $relativePaths): bool
    {
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');
        foreach ($relativePaths as $relPath) {
            $cursor = $root . '/' . ltrim($relPath, '/');
            while ($cursor !== '' && $cursor !== $root && !file_exists($cursor)) {
                $parent = dirname($cursor);
                if ($parent === $cursor) {
                    break;
                }
                $cursor = $parent;
            }
            $checkTarget = file_exists($cursor) ? $cursor : $root;
            $parentDir = is_file($checkTarget) ? dirname($checkTarget) : $checkTarget;
            if (!is_writable($checkTarget) || !is_writable($parentDir)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Audits runtime environment readiness for platform update execution.
     *
     * @return array{
     *     passed: bool,
     *     checks: list<array{name: string, passed: bool, current: string, required: string}>
     * }
     */
    public function checkEnvironment(): array
    {
        $checks = [];

        $phpPassed = version_compare(PHP_VERSION, $this->minPhpVersion, '>=');
        $checks[] = [
            'name' => 'php_version',
            'passed' => $phpPassed,
            'current' => PHP_VERSION,
            'required' => '>= ' . $this->minPhpVersion,
        ];
        $allPassed = $phpPassed;

        foreach ($this->requiredExtensions as $ext) {
            $loaded = extension_loaded($ext);
            $checks[] = [
                'name' => 'ext_' . $ext,
                'passed' => $loaded,
                'current' => $loaded ? 'loaded' : 'missing',
                'required' => 'loaded',
            ];
            $allPassed = $allPassed && $loaded;
        }

        foreach ($this->checkWritableDirectories() as $dirCheck) {
            $checks[] = $dirCheck;
            $allPassed = $allPassed && $dirCheck['passed'];
        }

        $diskCheck = $this->checkDiskSpace();
        $checks[] = $diskCheck;
        $allPassed = $allPassed && $diskCheck['passed'];

        $lockCheck = $this->checkMaintenanceLock();
        $checks[] = $lockCheck;
        $allPassed = $allPassed && $lockCheck['passed'];

        $dbCheck = $this->checkDatabaseEngine();
        if ($dbCheck !== null) {
            $checks[] = $dbCheck;
            $allPassed = $allPassed && $dbCheck['passed'];
        }

        return [
            'passed' => $allPassed,
            'checks' => $checks,
        ];
    }

    /**
     * Asserts that upgrading from the current version to the target version is permitted.
     *
     * @throws UpdaterException If target version is empty or would downgrade the installation.
     */
    public function assertVersionUpgradeAllowed(
        ?string $currentVersion,
        string $targetVersion,
        bool $allowSameVersionReinstall = true
    ): void {
        $cleanTarget = trim($targetVersion);
        if ($cleanTarget === '') {
            throw new UpdaterException('Target update version cannot be empty.');
        }

        $cleanCurrent = $currentVersion !== null ? trim($currentVersion) : '';
        if ($cleanCurrent === '') {
            return;
        }

        $operator = $allowSameVersionReinstall ? '<' : '<=';
        if (version_compare($cleanTarget, $cleanCurrent, $operator)) {
            throw new UpdaterException(sprintf(
                'Version downgrade or re-installation blocked: installed version is %s, package version is %s.',
                $cleanCurrent,
                $cleanTarget
            ));
        }
    }

    /**
     * @return list<array{name: string, passed: bool, current: string, required: string}>
     */
    private function checkWritableDirectories(): array
    {
        $root = rtrim(str_replace('\\', '/', $this->projectRoot), '/');
        $results = [];
        foreach (self::MUTABLE_STORAGE_DIRS as $relDir) {
            $writable = $this->ensureAndCheckStorageDir($root . '/' . $relDir);
            $results[] = $this->buildWritableCheckResult($relDir, $writable);
        }
        $rootWritable = is_dir($root) && is_writable($root);
        foreach (self::IN_PLACE_CODE_DIRS as $codeDir) {
            $writable = $this->isCodeDirWritable($root . '/' . $codeDir, $rootWritable);
            $results[] = $this->buildWritableCheckResult($codeDir, $writable);
        }
        foreach (self::OPTIONAL_EXISTING_CODE_DIRS as $optDir) {
            $fullPath = $root . '/' . $optDir;
            if (is_dir($fullPath)) {
                $results[] = $this->buildWritableCheckResult($optDir, is_writable($fullPath));
            }
        }

        return $results;
    }

    private function ensureAndCheckStorageDir(string $fullPath): bool
    {
        if (!is_dir($fullPath)) {
            try {
                FileHelper::ensureDirectory($fullPath);
            } catch (RuntimeException) {
                return false;
            }
        }

        return is_dir($fullPath) && is_writable($fullPath);
    }

    private function isCodeDirWritable(string $fullPath, bool $rootWritable): bool
    {
        return is_dir($fullPath) ? is_writable($fullPath) : (!file_exists($fullPath) && $rootWritable);
    }

    /**
     * @return array{name: string, passed: bool, current: string, required: string}
     */
    private function buildWritableCheckResult(string $relDir, bool $writable): array
    {
        return [
            'name' => 'writable_' . str_replace('/', '_', $relDir),
            'passed' => $writable,
            'current' => $writable ? 'writable' : 'read-only',
            'required' => 'writable',
        ];
    }

    /**
     * @return array{name: string, passed: bool, current: string, required: string}
     */
    private function checkDiskSpace(): array
    {
        $requiredBytes = max($this->minFreeDiskBytes, $this->archiveSizeBytes * 3);
        set_error_handler(static fn(): bool => true);
        try {
            $freeBytes = disk_free_space($this->projectRoot);
        } finally {
            restore_error_handler();
        }
        if ($freeBytes === false) {
            return [
                'name' => 'disk_free_space',
                'passed' => true,
                'current' => 'unknown',
                'required' => $this->formatBytes($requiredBytes),
            ];
        }

        $passed = $freeBytes >= $requiredBytes;

        return [
            'name' => 'disk_free_space',
            'passed' => $passed,
            'current' => $this->formatBytes((int) $freeBytes),
            'required' => '>= ' . $this->formatBytes($requiredBytes),
        ];
    }

    /**
     * @return array{name: string, passed: bool, current: string, required: string}
     */
    private function checkMaintenanceLock(): array
    {
        $lockActive = (new MaintenanceModeLockService($this->projectRoot))->isActive();

        return [
            'name' => 'maintenance_lock',
            'passed' => !$lockActive,
            'current' => $lockActive ? 'locked' : 'unlocked',
            'required' => 'unlocked',
        ];
    }

    /**
     * @return ?array{name: string, passed: bool, current: string, required: string}
     */
    private function checkDatabaseEngine(): ?array
    {
        if ($this->pdo === null) {
            return null;
        }
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver !== 'mysql') {
            return null;
        }
        $stmt = $this->pdo->query('SELECT VERSION()');
        $rawVer = $stmt !== false ? (string) $stmt->fetchColumn() : '';
        $isMariaDb = stripos($rawVer, 'mariadb') !== false;
        $numVer = preg_match('/\d+\.\d+(?:\.\d+)?/', $rawVer, $m) === 1 ? $m[0] : '0.0.0';
        $minVer = $isMariaDb ? '10.6.0' : '8.0.0';
        $passed = $rawVer === '' || version_compare($numVer, $minVer, '>=');

        return [
            'name' => 'db_engine_version',
            'passed' => $passed,
            'current' => $rawVer !== '' ? $rawVer : 'connected',
            'required' => $isMariaDb ? 'MariaDB >= 10.6' : 'MySQL >= 8.0',
        ];
    }

    private function formatBytes(int $bytes): string
    {
        return \App\Shared\Utils\ScalarNormalizer::formatBinaryBytes($bytes, false);
    }
}
