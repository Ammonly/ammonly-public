<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Command\SystemUpdateConsoleCommand;
use App\Core\Updater\Dto\UpdateManifestDto;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Security\ZipSecurityGuard;
use App\Core\Updater\Service\DeclarativeSchemaSynchronizer;
use App\Core\Updater\Service\PostUpdateFinalizerService;
use App\Core\Updater\Service\UpdateStatePersistenceService;
use App\Core\Updater\Validator\ManifestValidator;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use Exception;
use PDO;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Yiisoft\Files\FileHelper;
use ZipArchive;

/**
 * Automatically detects whether a CLI invocation targets a brand-new installation
 * or an in-place upgrade of an already installed Ammonly instance.
 */
final readonly class InstallationModeDetector
{
    public const string MODE_FRESH_INSTALL = 'fresh_install';
    public const string MODE_PACKAGE_UPGRADE = 'package_upgrade';
    public const string MODE_INPLACE_UPGRADE = 'inplace_upgrade';
    public const string MODE_ALREADY_UP_TO_DATE = 'already_up_to_date';
    public const string MODE_BLOCKED_REINSTALL = 'blocked_reinstall';

    public function __construct(
        private string $rootDir,
        private ?PDO $pdo = null,
        private ?SystemUpdateConsoleCommand $updateCommand = null,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     * @return array{
     *     mode: string,
     *     package_path: ?string,
     *     installed_version: ?string,
     *     manifest_version: ?string,
     *     manifest_from_version: ?string
     * }
     */
    public function detect(array $options): array
    {
        $pkgPath = $this->resolvePackageOption($options);
        $isInstalled = $this->isSystemInstalled();
        $isAgentOrBlueprint = isset($options['agent']) || isset($options['agent_mode'])
            || !empty($options['_blueprint_override']) || isset($options['blueprint']);
        $isForce = isset($options['force']) || isset($options['f']);

        if (!$isInstalled || ($isAgentOrBlueprint && $isForce && $pkgPath === null)) {
            return [
                'mode' => self::MODE_FRESH_INSTALL,
                'package_path' => $pkgPath,
                'installed_version' => null,
                'manifest_version' => null,
                'manifest_from_version' => null,
            ];
        }

        $installedVersion = $this->resolveInstalledVersion();
        $rootManifest = $this->readRootManifest();
        if ($pkgPath !== null) {
            $mode = self::MODE_PACKAGE_UPGRADE;
        } elseif ($this->hasExplicitFreshInstallFlags($options)) {
            $mode = self::MODE_BLOCKED_REINSTALL;
        } else {
            $hasUnpackedNewerRelease = $rootManifest !== null
                && $installedVersion !== null
                && trim($installedVersion) !== ''
                && version_compare($rootManifest->version, $installedVersion, '>');
            $mode = $hasUnpackedNewerRelease ? self::MODE_INPLACE_UPGRADE : self::MODE_ALREADY_UP_TO_DATE;
        }

        return [
            'mode' => $mode,
            'package_path' => $mode === self::MODE_PACKAGE_UPGRADE ? $pkgPath : null,
            'installed_version' => $installedVersion,
            'manifest_version' => $rootManifest?->version,
            'manifest_from_version' => $rootManifest?->fromVersion,
        ];
    }

    public function isSystemInstalled(): bool
    {
        return InstanceConfigPaths::isInstalled($this->rootDir)
            || is_file($this->rootDir . '/storage/installed.lock');
    }

    /**
     * Unpacks a verified universal release `.zip` into an uninitialized target directory prior to fresh installation.
     */
    public function unpackFreshPackage(string $packagePath): bool
    {
        $resolved = $this->resolvePackageFilePath($packagePath);
        if (!is_file($resolved)) {
            fwrite(STDERR, sprintf("Error: Release package archive not found: '%s'.\n", $packagePath));
            return false;
        }
        try {
            (new ZipSecurityGuard())->validateArchive($resolved);
            $tmpDir = sys_get_temp_dir() . '/ammonly_fresh_unpack_' . bin2hex(random_bytes(6));
            FileHelper::ensureDirectory($tmpDir, 0700);
            try {
                $zip = new ZipArchive();
                if ($zip->open($resolved, ZipArchive::RDONLY) !== true || !$zip->extractTo($tmpDir)) {
                    throw new UpdaterException('Unable to extract release ZIP archive.');
                }
                $zip->close();
                $srcRoot = is_dir($tmpDir . '/ammonly') ? ($tmpDir . '/ammonly') : $tmpDir;
                FileHelper::copyDirectory($srcRoot, $this->rootDir);
                $this->restoreExecutablePermissions();
            } finally {
                FileHelper::removeDirectory($tmpDir);
            }
            return true;
        } catch (Exception $e) {
            fwrite(STDERR, 'Error unpacking release archive: ' . $e->getMessage() . "\n");
            return false;
        }
    }

    /**
     * @param array{
     *     mode: string,
     *     package_path: ?string,
     *     installed_version: ?string,
     *     manifest_version: ?string,
     *     manifest_from_version: ?string
     * } $detection
     * @param array<string, mixed> $options
     */
    public function handleInstalledInstanceAction(array $detection, array $options, ?OutputInterface $out = null): int
    {
        if ($detection['mode'] === self::MODE_ALREADY_UP_TO_DATE) {
            $ver = $detection['installed_version'] ?? $detection['manifest_version'] ?? 'current';
            echo sprintf(
                "[AUTO-DETECT] Ammonly is already installed and up to date (v%s).\n"
                . "To apply a signed release upgrade, pass the release archive:\n"
                . "  ./install.sh /path/to/ammonly-v<next>.zip\n",
                $ver
            );
            return 0;
        }

        if ($detection['mode'] === self::MODE_PACKAGE_UPGRADE && $detection['package_path'] !== null) {
            return $this->runSignedPackageUpgrade($detection['package_path'], $options, $out);
        }

        $exitCode = 1;
        if ($detection['mode'] === self::MODE_INPLACE_UPGRADE) {
            $exitCode = $this->runUnpackedInPlaceReconciliation($detection, $options);
        } else {
            fwrite(
                STDERR,
                "Error: System is already installed (config/settings/installed.php exists). Re-installation blocked.\n"
            );
        }

        return $exitCode;
    }

    /** @param array<string, mixed> $options */
    private function runSignedPackageUpgrade(string $rawPackagePath, array $options, ?OutputInterface $out): int
    {
        $profile = $this->resolveActiveProfile($options);
        echo sprintf(
            "[AUTO-DETECT] Existing installation detected (tier '%s') — switching to signed in-place upgrade...\n",
            $profile
        );

        $force = isset($options['force']) || isset($options['f']) || isset($options['non-interactive']);
        $inputParams = [
            'package' => $this->resolvePackageFilePath($rawPackagePath),
            '--profile' => $profile,
        ];
        if ($force) {
            $inputParams['--force'] = true;
        }
        if (isset($options['allow-unsupported-jump'])) {
            $inputParams['--allow-unsupported-jump'] = true;
        }
        $adminUser = trim((string) ($options['db-admin-user'] ?? ''));
        if ($adminUser !== '') {
            $inputParams['--db-admin-user'] = $adminUser;
        }
        if (isset($options['db-admin-pass']) && is_string($options['db-admin-pass'])) {
            $inputParams['--db-admin-pass'] = $options['db-admin-pass'];
        }

        $input = new ArrayInput($inputParams);
        $input->setInteractive(!$force);
        $cmd = $this->updateCommand ?? new SystemUpdateConsoleCommand($this->rootDir, pdo: $this->pdo);

        return $cmd->run($input, $out ?? new ConsoleOutput());
    }

    /**
     * @param array{
     *     mode: string,
     *     package_path: ?string,
     *     installed_version: ?string,
     *     manifest_version: ?string,
     *     manifest_from_version: ?string
     * } $detection
     * @param array<string, mixed> $options
     */
    private function runUnpackedInPlaceReconciliation(array $detection, array $options): int
    {
        $manifest = $this->readRootManifest();
        if ($manifest === null) {
            fwrite(STDERR, "Error: Valid manifest.json not found in root directory for in-place upgrade.\n");
            return 1;
        }
        $allowJump = isset($options['allow-unsupported-jump']);
        $profile = $this->resolveActiveProfile($options);
        $validator = new ManifestValidator(requireSignature: false, allowUnsupportedJump: $allowJump);
        $errors = $validator->validate($manifest, $detection['installed_version'], 1, $profile, $allowJump);
        if ($errors !== []) {
            fwrite(STDERR, 'Error: In-place upgrade blocked — ' . implode('; ', $errors) . "\n");
            return 1;
        }

        echo sprintf(
            "[AUTO-DETECT] Reconciling unpacked release v%s (from installed v%s) on tier '%s'...\n",
            $manifest->version,
            (string) $detection['installed_version'],
            $profile
        );

        try {
            $adminUser = trim((string) ($options['db-admin-user'] ?? ''));
            $adminPass = isset($options['db-admin-pass']) ? (string) $options['db-admin-pass'] : null;
            $pdo = $this->pdo
                ?? FallbackPdoResolver::resolveSchemaAdminConnection(null, $adminUser ?: null, $adminPass)
                ?? FallbackPdoResolver::resolveDefaultConnection();
            if ($pdo !== null) {
                $sync = new DeclarativeSchemaSynchronizer($pdo, $this->rootDir);
                $finalizer = new PostUpdateFinalizerService(
                    $this->rootDir, $pdo, $sync, new TierPhysicalTableSynchronizer(), true, $profile
                );
                $finalizer->finalize();
            }
            $tier = AppTier::tryFromProfile($profile) ?? AppTier::from('panel');
            $state = new UpdateStatePersistenceService($this->rootDir, $pdo, null, $tier);
            $state->persistVersionState($manifest->version, $manifest->epoch, null, $this->rootDir, [
                'from_version' => $detection['installed_version'],
                'operation_type' => 'cli_unpacked',
                'applied_by' => 'bin/install',
            ]);
            $state->purgeCache();
            echo sprintf("Successfully upgraded instance to v%s.\n", $manifest->version);
            $exitCode = 0;
        } catch (Exception $e) {
            fwrite(STDERR, 'Error finalizing in-place upgrade: ' . $e->getMessage() . "\n");
            $exitCode = 1;
        }

        return $exitCode;
    }

    /** @param array<string, mixed> $options */
    private function hasExplicitFreshInstallFlags(array $options): bool
    {
        foreach (['default', 'config', 'agent', 'agent_mode', 'email', 'tiers', 'tier', 'p'] as $flag) {
            if (isset($options[$flag])) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, mixed> $options */
    private function resolvePackageOption(array $options): ?string
    {
        $raw = isset($options['package']) && is_string($options['package']) ? trim($options['package']) : '';
        return $raw !== '' ? $raw : null;
    }

    private function resolvePackageFilePath(string $rawPath): string
    {
        return (str_starts_with($rawPath, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $rawPath) === 1)
            ? $rawPath
            : rtrim($this->rootDir, '/\\') . '/' . ltrim($rawPath, '/\\');
    }

    /** @param array<string, mixed> $options */
    private function resolveActiveProfile(array $options): string
    {
        $explicit = strtolower(trim((string) ($options['profile'] ?? $options['tier'] ?? $options['p'] ?? '')));
        if ($explicit !== '' && AppTier::tryFromProfile($explicit) !== null) {
            return $explicit;
        }
        $topology = TopologyManifestWriter::load($this->rootDir);
        $enabled = is_array($topology['enabled_tiers'] ?? null) ? $topology['enabled_tiers'] : [];
        if (in_array('panel', $enabled, true)) {
            return 'panel';
        }
        $firstEnabled = ($enabled !== [] && is_string($enabled[0]) && AppTier::tryFromProfile($enabled[0]) !== null)
            ? $enabled[0]
            : null;

        return $firstEnabled ?? UpdateStatePersistenceService::detectInstalledTier($this->rootDir)->value;
    }

    private function resolveInstalledVersion(): ?string
    {
        $tier = AppTier::tryFromProfile($this->resolveActiveProfile([])) ?? AppTier::from('panel');
        $pdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        $state = new UpdateStatePersistenceService($this->rootDir, $pdo, null, $tier);

        return $state->resolveCurrentVersion() ?? $state->loadInstalledManifest()?->version;
    }

    private function readRootManifest(): ?UpdateManifestDto
    {
        $file = rtrim($this->rootDir, '/\\') . '/manifest.json';
        if (is_link($file) || !is_file($file) || !is_readable($file)) {
            return null;
        }
        $raw = (string) @file_get_contents($file);
        $data = $raw !== '' && json_validate($raw) ? json_decode($raw, true) : null;

        return is_array($data) ? UpdateManifestDto::fromArray($data) : null;
    }

    private function restoreExecutablePermissions(): void
    {
        if (is_file($this->rootDir . '/install.sh')) {
            @chmod($this->rootDir . '/install.sh', 0755);
        }
        foreach (glob($this->rootDir . '/bin/*') ?: [] as $binFile) {
            if (is_file($binFile) && !str_ends_with($binFile, '.php')) {
                @chmod($binFile, 0755);
            }
        }
    }
}
