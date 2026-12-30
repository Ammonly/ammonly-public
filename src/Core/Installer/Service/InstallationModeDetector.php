<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use PDO;
use Symfony\Component\Console\{Input\ArrayInput, Output\ConsoleOutput, Output\OutputInterface};
use ZipArchive;
use App\Core\Updater\Dto\{KeyRingEntryDto, UpdateManifestDto};
use App\Core\Updater\Security\KeyRing\{JsonFileKeyRing, KeyRingRotationService, TufKeyringPersistenceHelper};
use App\Core\Updater\Service\{
    DatabaseBackupService, DeclarativeSchemaSynchronizer, MaintenanceModeLockService, ManifestMinUpgradeFloorGuard,
    PostUpdateFinalizerService, UpdateStatePersistenceService
};
use App\Core\Database\FallbackPdoResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Command\SystemUpdateConsoleCommand;
use App\Core\Updater\Contract\KeyRingInterface;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Security\ZipSecurityGuard;
use App\Core\Updater\Validator\ManifestValidator;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use Yiisoft\Files\FileHelper;

/**
 * Automatically detects fresh installation vs in-place upgrade of an already installed Ammonly instance.
 * @phpstan-type ModeDetection array{
 *     mode:string, package_path:?string, installed_version:?string,
 *     manifest_version:?string, manifest_from_version:?string
 * }
 */
final readonly class InstallationModeDetector
{
    public const string MODE_FRESH_INSTALL = 'fresh_install';
    public const string MODE_PACKAGE_UPGRADE = 'package_upgrade';
    public const string MODE_INPLACE_UPGRADE = 'inplace_upgrade';
    public const string MODE_ALREADY_UP_TO_DATE = 'already_up_to_date';
    public const string MODE_BLOCKED_REINSTALL = 'blocked_reinstall';

    public function __construct(
        private string $rootDir, private ?PDO $pdo = null, private ?SystemUpdateConsoleCommand $updateCommand = null,
    ) {
    }

    /** @param array<string, mixed> $options @return ModeDetection */
    public function detect(array $options): array
    {
        $pkgPath = $this->resolvePackageOption($options);
        $isInstalled = $this->isSystemInstalled();
        $isAgentOrBlueprint = isset($options['agent']) || isset($options['agent_mode'])
            || !empty($options['_blueprint_override']) || isset($options['blueprint']);
        $isForce = isset($options['force']) || isset($options['f']);

        if (!$isInstalled || ($isAgentOrBlueprint && $isForce && $pkgPath === null)) {
            return [
                'mode' => self::MODE_FRESH_INSTALL, 'package_path' => $pkgPath,
                'installed_version' => null, 'manifest_version' => null, 'manifest_from_version' => null,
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
            'mode' => $mode, 'package_path' => $mode === self::MODE_PACKAGE_UPGRADE ? $pkgPath : null,
            'installed_version' => $installedVersion, 'manifest_version' => $rootManifest?->version,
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
    public function unpackFreshPackage(
        string $packagePath,
        bool $allowUnsigned = false,
        ?KeyRingInterface $keyRingOverride = null,
    ): bool {
        $resolved = $this->resolvePackageFilePath($packagePath);
        if (!is_file($resolved)) {
            fwrite(STDERR, sprintf("Error: Release package archive not found: '%s'.\n", $packagePath));
            return false;
        }
        try {
            $effectiveRing = $this->verifyFreshPackageArchive($resolved, $allowUnsigned, $keyRingOverride);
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
                TufKeyringPersistenceHelper::persistCommittedRotation($this->rootDir, null, $effectiveRing);
            } finally {
                FileHelper::removeDirectory($tmpDir);
            }
            return true;
        } catch (Exception $e) {
            fwrite(STDERR, 'Error unpacking release archive: ' . $e->getMessage() . "\n");
            return false;
        }
    }

    private function verifyFreshPackageArchive(
        string $resolvedZipPath,
        bool $allowUnsigned,
        ?KeyRingInterface $keyRingOverride,
    ): ?KeyRingInterface {
        $security = new ZipSecurityGuard();
        if ($allowUnsigned) {
            $security->validateArchive($resolvedZipPath);
            return null;
        }
        $initialRing = $keyRingOverride ?? $this->resolveBundledKeyRing();
        if ($initialRing === null) {
            throw new UpdaterException(
                'Trusted release keyring is missing. Pass --allow-unsigned only for local development builds.'
            );
        }
        $effectiveRing = (new KeyRingRotationService())->verifyEnvelopeAndRotateIfPresent(
            $resolvedZipPath, $initialRing, $security, [KeyRingEntryDto::ROLE_RELEASE], null, true
        );
        $manifest = (new UpdateStatePersistenceService($this->rootDir))->readManifestFromZip($resolvedZipPath);
        if ($manifest->isHotfix()) {
            throw new UpdaterException('Hotfix archives cannot be used for fresh installation.');
        }
        $validator = new ManifestValidator(keyRing: $effectiveRing, requireSignature: true);
        $errors = $validator->validate($manifest, null, 0, null);
        if ($errors !== []) {
            throw new UpdaterException('Release manifest verification failed: ' . implode('; ', $errors));
        }
        PostUpdateFinalizerService::verifyArchivePackageBindings($manifest, $resolvedZipPath);

        return $effectiveRing;
    }

    /** @param ModeDetection $detection @param array<string, mixed> $options */
    public function handleInstalledInstanceAction(array $detection, array $options, ?OutputInterface $out = null): int
    {
        if ($detection['mode'] === self::MODE_PACKAGE_UPGRADE && $detection['package_path'] !== null) {
            return $this->runSignedPackageUpgrade($detection['package_path'], $options, $out);
        }
        if ($detection['mode'] === self::MODE_INPLACE_UPGRADE) {
            return $this->runUnpackedInPlaceReconciliation($detection, $options);
        }
        if ($detection['mode'] === self::MODE_ALREADY_UP_TO_DATE) {
            $floorErr = $this->resolveInstalledDatabaseFloorError($options);
            if ($floorErr !== null) {
                fwrite(STDERR, 'Error: In-place upgrade blocked — ' . $floorErr . "\n");
                $exitCode = 1;
            } else {
                $ver = $detection['installed_version'] ?? $detection['manifest_version'] ?? 'current';
                echo sprintf(
                    "[AUTO-DETECT] Ammonly is already installed and up to date (v%s).\n"
                    . "To apply a signed release upgrade, pass the release archive:\n"
                    . "  ./install.sh /path/to/ammonly-v<next>.zip\n",
                    $ver
                );
                $exitCode = 0;
            }
        } else {
            fwrite(STDERR, "Error: System is already installed (config/settings/installed.php). Re-install blocked.\n");
            $exitCode = 1;
        }

        return $exitCode;
    }

    /** @param array<string, mixed> $options */
    private function resolveInstalledDatabaseFloorError(array $options): ?string
    {
        $pdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        if ($pdo === null) { return null; }
        try {
            (new ManifestMinUpgradeFloorGuard($pdo, $this->rootDir, $this->resolveActiveProfile($options)))
                ->assertSatisfied();
            return null;
        } catch (UpdaterException $e) {
            return $e->getMessage();
        }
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
        $inputParams = ['package' => $this->resolvePackageFilePath($rawPackagePath), '--profile' => $profile];
        if ($force) { $inputParams['--force'] = true; }
        if (isset($options['allow-unsupported-jump'])) { $inputParams['--allow-unsupported-jump'] = true; }
        if (($adminUser = trim((string) ($options['db-admin-user'] ?? ''))) !== '') {
            $inputParams['--db-admin-user'] = $adminUser;
        }
        if (isset($options['db-admin-pass']) && is_string($options['db-admin-pass'])) {
            $inputParams['--db-admin-pass'] = $options['db-admin-pass'];
        }
        if (isset($options['insecure-cli-secrets'])) { $inputParams['--insecure-cli-secrets'] = true; }
        $input = new ArrayInput($inputParams);
        $input->setInteractive(!$force);
        $cmd = $this->updateCommand ?? new SystemUpdateConsoleCommand($this->rootDir, pdo: $this->pdo);

        return $cmd->run($input, $out ?? new ConsoleOutput());
    }

    /** @param ModeDetection $detection @param array<string, mixed> $options */
    private function runUnpackedInPlaceReconciliation(array $detection, array $options): int
    {
        $manifest = $this->readRootManifest();
        $installedVersion = $detection['installed_version'];
        if ($manifest === null || $installedVersion === null || trim($installedVersion) === '') {
            fwrite(STDERR, "Error: Valid manifest.json or installed baseline version not found for upgrade.\n");
            return 1;
        }
        $allowJump = isset($options['allow-unsupported-jump']);
        $allowUnsigned = isset($options['allow-unsigned']);
        $profile = $this->resolveActiveProfile($options);
        $tier = AppTier::tryFromProfile($profile) ?? AppTier::from('panel');
        $adminUser = trim((string) ($options['db-admin-user'] ?? ''));
        $adminPass = isset($options['db-admin-pass']) ? (string) $options['db-admin-pass'] : null;

        try {
            $pdo = $this->pdo
                ?? FallbackPdoResolver::resolveSchemaAdminConnection(null, $adminUser ?: null, $adminPass)
                ?? FallbackPdoResolver::resolveDefaultConnection();
            $state = new UpdateStatePersistenceService($this->rootDir, $pdo, null, $tier);
            $rings = $allowUnsigned
                ? ['anchor' => null, 'effective' => null]
                : TufKeyringPersistenceHelper::resolveUnpackedUpgradeKeyRings($this->rootDir);
            $validator = new ManifestValidator(
                keyRing: $rings['effective'], requireSignature: !$allowUnsigned, allowUnsupportedJump: $allowJump
            );
            $errors = $validator->validate(
                $manifest, $installedVersion, $state->resolveCurrentEpoch(), $profile, $allowJump
            );
            if (($blockError = $this->resolveUnpackedPreconditionError($manifest, $errors)) !== null) {
                fwrite(STDERR, $blockError . "\n");
                return 1;
            }
            echo sprintf(
                "[AUTO-DETECT] Reconciling unpacked release v%s (from installed v%s) on tier '%s'...\n",
                $manifest->version, $installedVersion, $profile
            );
            $lock = new MaintenanceModeLockService($this->rootDir);
            $lock->acquire($manifest->version);
            $dbBackup = null; $sqlBackupPath = null;
            try {
                if ($pdo !== null) {
                    $dbBackup = new DatabaseBackupService($pdo, rtrim($this->rootDir, '/\\') . '/storage/backups');
                    $sqlBackupPath = $dbBackup->createBackup(
                        $manifest->version, DatabaseBackupService::PREFIX_PRE_UPDATE
                    );
                    $sync = new DeclarativeSchemaSynchronizer($pdo, $this->rootDir);
                    (new PostUpdateFinalizerService(
                        $this->rootDir, $pdo, $sync, new TierPhysicalTableSynchronizer(), true, $profile
                    ))->finalize();
                }
                TufKeyringPersistenceHelper::persistCommittedRotation(
                    $this->rootDir, $rings['anchor'], $rings['effective']
                );
                $state->persistVersionState($manifest->version, $manifest->epoch, null, $this->rootDir, [
                    'from_version' => $installedVersion, 'operation_type' => 'cli_unpacked',
                    'applied_by' => 'bin/install',
                ]);
                $state->purgeCache();
                echo sprintf("Successfully upgraded instance to v%s.\n", $manifest->version);
                $exitCode = 0;
            } catch (Exception $finalizeErr) {
                if ($dbBackup !== null && $sqlBackupPath !== null && is_file($sqlBackupPath)) {
                    $dbBackup->restoreBackup($sqlBackupPath);
                }
                throw $finalizeErr;
            } finally {
                $lock->release();
            }
        } catch (Exception $e) {
            fwrite(STDERR, 'Error finalizing in-place upgrade: ' . $e->getMessage() . "\n");
            $exitCode = 1;
        }
        return $exitCode;
    }

    /** @param list<string> $manifestErrors */
    private function resolveUnpackedPreconditionError(UpdateManifestDto $manifest, array $manifestErrors): ?string
    {
        if ($manifestErrors !== []) { return 'Error: In-place upgrade blocked — ' . implode('; ', $manifestErrors); }
        $fileErrors = TufKeyringPersistenceHelper::verifyUnpackedManifestFiles(
            $this->rootDir, $manifest, new ZipSecurityGuard()
        );
        return $fileErrors !== []
            ? 'Error: Unpacked file integrity check failed — ' . implode('; ', $fileErrors) : null;
    }

    /** @param array<string, mixed> $options */
    private function hasExplicitFreshInstallFlags(array $options): bool
    {
        return array_any(
            ['default', 'config', 'agent', 'agent_mode', 'email', 'tiers', 'tier', 'p'],
            static fn(string $flag): bool => isset($options[$flag])
        );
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
            ? $rawPath : rtrim($this->rootDir, '/\\') . '/' . ltrim($rawPath, '/\\');
    }
    /** @param array<string, mixed> $options */
    private function resolveActiveProfile(array $options): string
    {
        $explicit = strtolower(trim((string) ($options['profile'] ?? $options['tier'] ?? $options['p'] ?? '')));
        if ($explicit !== '' && AppTier::tryFromProfile($explicit) !== null) { return $explicit; }
        $topology = TopologyManifestWriter::load($this->rootDir);
        $enabled = is_array($topology['enabled_tiers'] ?? null) ? $topology['enabled_tiers'] : [];
        if (in_array('panel', $enabled, true)) { return 'panel'; }
        $firstEnabled = ($enabled !== [] && is_string($enabled[0]) && AppTier::tryFromProfile($enabled[0]) !== null)
            ? $enabled[0] : null;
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
    private function resolveBundledKeyRing(): ?JsonFileKeyRing
    {
        $root = rtrim($this->rootDir, '/\\');
        $fallback = dirname(__DIR__, 4);
        foreach ([
            $root . '/config/updater/tuf_bootstrap_keyring.json', $root . '/config/updater/keyring.json',
            $fallback . '/config/updater/tuf_bootstrap_keyring.json', $fallback . '/config/updater/keyring.json',
        ] as $path) {
            if (!is_link($path) && is_file($path) && is_readable($path)
                && ($ring = JsonFileKeyRing::fromFile($path))->getAllKeys() !== []
            ) {
                return $ring;
            }
        }
        return null;
    }
    private function restoreExecutablePermissions(): void
    {
        if (is_file($this->rootDir . '/install.sh')) { @chmod($this->rootDir . '/install.sh', 0755); }
        foreach (glob($this->rootDir . '/bin/*') ?: [] as $binFile) {
            if (is_file($binFile) && !str_ends_with($binFile, '.php')) { @chmod($binFile, 0755); }
        }
    }
}
