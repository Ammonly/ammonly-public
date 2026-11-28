<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cache\Service\RuntimeCachePurgerService;
use App\Core\Engine\Application\Service\MetadataCompilerService;
use App\Core\Installer\Dto\TierInstallDefinition;
use App\Core\Module\Application\Service\ModuleAutoRegistrar;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Service\DeclarativeSchemaSynchronizer;
use Exception;
use PDO;

/**
 * Provisions production workspace extension overlays (`extensions/<slug>/overlay/`) deterministically
 * after core tier installation or during targeted schema/metadata synchronization.
 */
final readonly class ExtensionOverlayProvisioner
{
    public function __construct(
        private string $rootDir,
        private ?SqlDatasetImporter $datasetImporter = null,
    ) {
    }

    /**
     * Determines whether extension overlay provisioning should execute for the current option set.
     *
     * @param array<string, mixed> $options
     */
    public function shouldRun(array $options): bool
    {
        if (isset($options['without-extensions'])) {
            return false;
        }
        if (isset($options['with-extensions'])) {
            return WorkspaceExtensionBridge::ensureAutoloaded($this->rootDir);
        }

        return WorkspaceExtensionBridge::hasAutoOverlayExtensions($this->rootDir);
    }

    /**
     * Runs overlay provisioning when enabled via CLI flag or extension manifest `auto_overlay => true`.
     *
     * @param list<TierInstallDefinition> $tiersToRun
     * @param array<string, mixed>        $options
     */
    public function provisionIfEnabled(?PDO $pdo, array $tiersToRun, array $options = []): void
    {
        if ($pdo === null || $tiersToRun === [] || !$this->shouldRun($options)) {
            return;
        }

        $this->provision($pdo, $tiersToRun, $options);
    }

    /**
     * Applies declarative extension schemas, overlay modules, tier SQL overlays, runner hooks,
     * cross-tier catalog synchronization, and compiled metadata regeneration.
     *
     * @param list<TierInstallDefinition> $tiersToRun
     * @param array<string, mixed>        $options
     * @return array{schema_applied: int, tiers_provisioned: int, sql_files_imported: int}
     */
    public function provision(PDO $pdo, array $tiersToRun, array $options = []): array
    {
        WorkspaceExtensionBridge::ensureAutoloaded($this->rootDir);
        $schemaFiles = $this->collectExtensionSchemaFiles($tiersToRun);
        $schemaResult = $schemaFiles !== []
            ? (new DeclarativeSchemaSynchronizer($pdo, $this->rootDir, explicitSqlFiles: $schemaFiles))->fix()
            : ['applied' => 0];
        $importer = $this->datasetImporter ?? new SqlDatasetImporter();
        $sqlFilesImported = 0;

        foreach ($tiersToRun as $tierDef) {
            $profile = $tierDef->name;
            $prefix = $tierDef->prefix;
            ModuleAutoRegistrar::install($pdo, $this->rootDir, $profile, 1, $prefix, [], true);
            $sqlFilesImported += $this->importTierOverlaySql($importer, $pdo, $profile, $prefix);
            WorkspaceExtensionBridge::runOverlayForTier($pdo, $this->rootDir, $profile, $prefix, $options);
            ModuleAssetPublisher::publishAll($this->rootDir, $profile);
        }

        TierPhysicalTableSynchronizer::synchronize($pdo);
        foreach ($tiersToRun as $tierDef) {
            $this->recompileTierMetadataAndPurgeCache($pdo, $tierDef->name, $tierDef->prefix);
        }

        return [
            'schema_applied' => $schemaResult['applied'],
            'tiers_provisioned' => count($tiersToRun),
            'sql_files_imported' => $sqlFilesImported,
        ];
    }

    /**
     * @param list<TierInstallDefinition> $tiersToRun
     * @return list<string>
     */
    private function collectExtensionSchemaFiles(array $tiersToRun): array
    {
        $root = rtrim(str_replace('\\', '/', $this->rootDir), '/');
        $patterns = [
            $root . '/extensions/*/src/Modules/*/Infrastructure/Sql/*schema*.sql',
            $root . '/extensions/*/src/Modules/*/*/Infrastructure/Sql/*schema*.sql',
            $root . '/extensions/*/overlay/Modules/*/Infrastructure/Sql/*schema*.sql',
            $root . '/extensions/*/overlay/Modules/*/*/Infrastructure/Sql/*schema*.sql',
        ];
        foreach ($tiersToRun as $tierDef) {
            $patterns[] = $root . '/extensions/*/overlay/sql/' . $tierDef->name . '/01_*.sql';
            $patterns[] = $root . '/extensions/*/overlay/sql/' . $tierDef->name . '/*schema*.sql';
        }

        $discovered = [];
        foreach ($patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                if (is_file($file)) {
                    $discovered[$file] = true;
                }
            }
        }
        $files = array_keys($discovered);
        sort($files);

        return $files;
    }

    private function importTierOverlaySql(
        SqlDatasetImporter $importer,
        PDO $pdo,
        string $profile,
        string $prefix,
    ): int {
        $root = rtrim(str_replace('\\', '/', $this->rootDir), '/');
        $candidates = glob($root . '/extensions/*/overlay/sql/' . $profile . '/*.sql') ?: [];
        natsort($candidates);

        $dmlFiles = [];
        foreach ($candidates as $filePath) {
            $lower = strtolower(basename($filePath));
            if (is_file($filePath) && !str_starts_with($lower, '01_') && !str_contains($lower, 'schema')) {
                $dmlFiles[] = $filePath;
            }
        }
        if ($dmlFiles === []) {
            return 0;
        }

        $importer->importDatasets(
            $pdo,
            [
                'Extension Overlay (' . $profile . ')' => [
                    'files' => $dmlFiles,
                    'apply_prefix' => false,
                    'enforce_tier_prefix' => true,
                ],
            ],
            $prefix,
            true
        );

        return count($dmlFiles);
    }

    private function recompileTierMetadataAndPurgeCache(PDO $pdo, string $profile, string $prefix): void
    {
        $tier = AppTier::fromProfile($profile);
        RuntimeCachePurgerService::purgeTier($this->rootDir, $tier, true, false);
        $tierCacheDir = (new TierStoragePathResolver())->getRuntimeCachePath($this->rootDir, $tier);
        $legacyBaseDir = rtrim($this->rootDir, '/\\') . '/runtime/cache';

        try {
            $compiledPath = (new MetadataCompilerService($pdo, $tierCacheDir, $prefix))->compile($profile);
            $canWriteLegacy = is_dir($legacyBaseDir)
                ? is_writable($legacyBaseDir)
                : is_writable(dirname($legacyBaseDir));
            if (is_file($compiledPath) && $canWriteLegacy) {
                $legacyTierDir = $legacyBaseDir . '/' . $profile;
                InstallerFileSystemHelper::ensureDirectory($legacyTierDir, 0755);
                InstallerFileSystemHelper::safeCopy($compiledPath, $legacyBaseDir . '/metadata_' . $profile . '.php');
                InstallerFileSystemHelper::safeCopy($compiledPath, $legacyTierDir . '/compiled_metadata.php');
            }
        } catch (Exception $e) {
            error_log('[ExtensionOverlayProvisioner] Metadata compile warning: ' . $e->getMessage());
        }
    }
}
