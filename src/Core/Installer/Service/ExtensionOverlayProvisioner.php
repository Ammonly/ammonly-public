<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cache\Service\RuntimeCachePurgerService;
use App\Core\Engine\Application\Service\MetadataCompilerService;
use App\Core\Installer\Dto\TierInstallDefinition;
use App\Core\Module\Application\Service\ModuleAutoRegistrar;
use App\Core\Plugin\Infrastructure\Persistence\SqlPluginPicklistSynchronizer;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Model\TierDescriptor;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Updater\Service\DeclarativeSchemaSynchronizer;
use App\Core\Updater\Service\ExtensionSqlDiscovery;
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
     * @param list<TierInstallDefinition|TierDescriptor> $tiersToRun
     * @param array<string, mixed>                       $options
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
     * @param list<TierInstallDefinition|TierDescriptor> $tiersToRun
     * @param array<string, mixed>                       $options
     * @return array{schema_applied: int, tiers_provisioned: int, sql_files_imported: int}
     */
    public function provision(PDO $pdo, array $tiersToRun, array $options = []): array
    {
        TierRegistry::setRootDir($this->rootDir);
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
            (new SqlPluginPicklistSynchronizer($pdo))->synchronizeForTier($this->rootDir, $prefix, $profile);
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
     * @param list<TierInstallDefinition|TierDescriptor> $tiersToRun
     * @return list<string>
     */
    private function collectExtensionSchemaFiles(array $tiersToRun): array
    {
        $tierNames = array_map(static fn(TierInstallDefinition|TierDescriptor $t): string => $t->name, $tiersToRun);

        return ExtensionSqlDiscovery::discoverExtensionDdlFiles($this->rootDir, $tierNames);
    }

    private function importTierOverlaySql(
        SqlDatasetImporter $importer,
        PDO $pdo,
        string $profile,
        string $prefix,
    ): int {
        $root = rtrim(str_replace('\\', '/', $this->rootDir), '/');
        $tierSqlCandidates = glob($root . '/extensions/*/tiers/' . $profile . '/sql/*.sql') ?: [];
        natsort($tierSqlCandidates);
        $overlayCandidates = glob($root . '/extensions/*/overlay/sql/' . $profile . '/*.sql') ?: [];
        natsort($overlayCandidates);
        $candidates = array_values(array_unique([...$tierSqlCandidates, ...$overlayCandidates]));

        $dmlFiles = array_values(array_filter(
            $candidates,
            static fn(string $filePath): bool => ExtensionSqlDiscovery::isDmlDatasetSqlFile($filePath)
        ));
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
