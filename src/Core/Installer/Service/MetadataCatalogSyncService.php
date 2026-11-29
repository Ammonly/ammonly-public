<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cache\Service\RuntimeCachePurgerService;
use App\Core\Installer\PostInstall\BuiltInApiAccountsPostInstallHook;
use App\Core\Installer\PostInstall\ProfilePermissionsPostInstallHook;
use App\Core\Installer\PostInstall\TierApiMethodsPostInstallHook;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Security\KeyRing\KeyRingRotationService;
use Exception;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Non-invasive declarative metadata synchronization service for live and upgraded instances.
 */
final class MetadataCatalogSyncService
{
    /** @var array<string, array{id: int, name: string, prefix: string, label: string}> */
    private const array TIER_CATALOG = [
        'panel' => ['id' => 1, 'name' => 'panel', 'prefix' => 'p_', 'label' => 'Panel Control Plane'],
        'helpdesk' => ['id' => 2, 'name' => 'helpdesk', 'prefix' => 'h_', 'label' => 'Customer Helpdesk'],
        'crm' => ['id' => 3, 'name' => 'crm', 'prefix' => 'c_', 'label' => 'SaaS CRM'],
        'shop' => ['id' => 4, 'name' => 'shop', 'prefix' => 's_', 'label' => 'Online Storefront'],
    ];

    /** @var list<string> */
    private const array PROFILE_METADATA_FILES = [
        '03_settings.sql', '05_modules.sql', '06_menu.sql',
        '07_widgets.sql', '07_layout_widgets.sql', '08_mail_templates.sql', '09_picklists.sql',
        '09_transactional_mail_templates.sql', '10_picklist_values.sql', '10_a_picklist_values_core.sql',
        '10_b_picklist_values_domain.sql', '66_actions.sql',
    ];

    /** @var list<string> System catalog tables whose ON DUPLICATE KEY UPDATE upserts are preserved on MySQL. */
    private const array UPSERTABLE_METADATA_SUFFIXES = [
        'core_picklist_records', 'core_picklist_value_records', 'core_action_records', 'core_widget_records',
        'core_record_widget_records', 'core_relation_record_widget_records', 'core_record_view_records',
        'core_layout_widgets',
    ];

    /** @var list<string> Subset of upsertable catalog tables safe to upsert from module SQL files across tiers. */
    private const array MODULE_SAFE_UPSERT_SUFFIXES = [
        'core_widget_records', 'core_record_widget_records',
        'core_relation_record_widget_records', 'core_record_view_records', 'core_layout_widgets',
    ];

    private readonly ProfilePermissionsPostInstallHook $permissionsHook;
    private readonly SqlPrefixTransformerService $prefixTransformer;
    private readonly ModuleDatasetResolver $datasetResolver;
    private readonly bool $hasCustomDatasetResolver;
    private readonly MetadataCatalogRepairer $repairer;

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $projectRoot,
        ?ProfilePermissionsPostInstallHook $permissionsHook = null,
        ?SqlPrefixTransformerService $prefixTransformer = null,
        ?ModuleDatasetResolver $datasetResolver = null,
        ?MetadataCatalogRepairer $repairer = null,
    ) {
        $this->permissionsHook = $permissionsHook ?? new ProfilePermissionsPostInstallHook();
        $this->prefixTransformer = $prefixTransformer ?? new SqlPrefixTransformerService();
        $this->hasCustomDatasetResolver = $datasetResolver !== null;
        $this->datasetResolver = $datasetResolver ?? new ModuleDatasetResolver();
        $this->repairer = $repairer ?? new MetadataCatalogRepairer($pdo);
    }

    /**
     * Synchronizes missing catalog metadata and system repairs across active tiers.
     *
     * @return array{
     *     tiers_synced: int,
     *     files_scanned: int,
     *     statements_applied: int,
     *     repairs_applied: int,
     *     cache_cleared: int
     * }
     */
    public function sync(?string $onlyProfile = null, bool $purgeCache = true): array
    {
        KeyRingRotationService::bootstrapLegacyPreTufKeyring($this->projectRoot);
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $this->healTierTableGrantsIfMysql($driver);
        $existingTables = $this->fetchExistingTables($driver);
        $targets = $this->resolveTargets($onlyProfile, $existingTables);
        $summary = [
            'tiers_synced' => 0,
            'files_scanned' => 0,
            'statements_applied' => 0,
            'repairs_applied' => 0,
            'cache_cleared' => 0,
        ];

        foreach ($targets as $profile => $tierConfig) {
            $prefix = $tierConfig['prefix'];
            $stats = $this->syncSingleTier($profile, $prefix, $driver, $existingTables);
            $this->permissionsHook->execute($this->pdo, $prefix, $tierConfig, []);
            $summary['tiers_synced']++;
            $summary['files_scanned'] += $stats['files'];
            $summary['statements_applied'] += $stats['applied'];
            $summary['repairs_applied'] += $stats['repairs'];
        }
        $reconciler = new MetadataCrossTierReconciler($this->pdo, $this->projectRoot);
        if ($onlyProfile === null && isset($existingTables['p_core_module_records'])) {
            $summary['repairs_applied'] += $reconciler->reconcile($driver, $existingTables);
        }
        $summary['repairs_applied'] += (new \App\Core\Updater\Service\SystemVersionBaselineRepairService())
            ->repairAllInstalledTiers($this->pdo, $this->projectRoot, $existingTables);
        foreach ($targets as $profile => $tierCfg) {
            $summary['cache_cleared'] += $this->purgeAndSeedTierApi($profile, $tierCfg, $existingTables, $purgeCache);
        }
        $reconciler->finalizeTierApiCatalogs($driver, $targets, $existingTables, $onlyProfile === null);

        return $summary;
    }

    private function healTierTableGrantsIfMysql(string $driver): void
    {
        if ($driver !== 'mysql') {
            return;
        }
        try {
            (new TierDatabasePrivilegeProvisioner($this->projectRoot))
                ->grantMissingTablePrivilegesToExistingTierUsers($this->pdo);
        } catch (Exception $e) {
            error_log('MetadataCatalogSyncService grant self-heal skipped: ' . $e->getMessage());
        }
    }

    /**
     * @param array{id: int, name: string, prefix: string, label: string} $tierConfig
     * @param array<string, bool>                                         $existingTables
     */
    private function purgeAndSeedTierApi(
        string $profile,
        array $tierConfig,
        array $existingTables,
        bool $purgeCache,
    ): int {
        $tier = AppTier::tryFromProfile($profile);
        if ($tier === null) {
            return 0;
        }
        $removed = $purgeCache
            ? RuntimeCachePurgerService::purgeTier($this->projectRoot, $tier, false, false)['removed_files']
            : 0;
        $prefix = $tierConfig['prefix'];
        if (isset($existingTables[$prefix . 'core_api_key_records'])) {
            (new BuiltInApiAccountsPostInstallHook())->execute($this->pdo, $prefix, $tierConfig, []);
        }
        if (isset($existingTables[$prefix . 'core_api_methods'])) {
            (new TierApiMethodsPostInstallHook())->execute($this->pdo, $prefix, $tierConfig, []);
        }

        return $removed;
    }

    /**
     * @param array<string, bool> $existingTables
     * @return array<string, array{id: int, name: string, prefix: string, label: string}>
     */
    private function resolveTargets(?string $onlyProfile, array $existingTables): array
    {
        $filter = null;
        if ($onlyProfile !== null && trim($onlyProfile) !== '') {
            $resolvedTier = AppTier::tryFromProfile(trim($onlyProfile));
            if ($resolvedTier === null) {
                throw new InvalidArgumentException(sprintf("Unknown tier profile '%s'.", trim($onlyProfile)));
            }
            $filter = $resolvedTier->profileName();
        }
        $targets = [];

        foreach (self::TIER_CATALOG as $profile => $config) {
            if ($filter !== null && $profile !== $filter) {
                continue;
            }
            if (!isset($existingTables[$config['prefix'] . 'core_module_records'])) {
                continue;
            }
            $targets[$profile] = $config;
        }

        return $targets;
    }

    /**
     * @param array<string, bool> $existingTables
     * @return array{files: int, applied: int, repairs: int}
     */
    private function syncSingleTier(
        string $profile,
        string $prefix,
        string $driver,
        array $existingTables,
    ): array {
        $sqlFiles = $this->collectTierSqlFiles($profile);
        $applied = 0;

        foreach ($sqlFiles as $filePath) {
            $applied += $this->applyMetadataFile($filePath, $prefix, $driver, $existingTables);
        }

        $repairs = $this->repairer->repairTier($prefix, $driver, $existingTables);

        return ['files' => count($sqlFiles), 'applied' => $applied, 'repairs' => $repairs];
    }

    /** @return list<string> */
    private function collectTierSqlFiles(string $profile): array
    {
        $root = rtrim(str_replace('\\', '/', $this->projectRoot), '/');
        $files = [];

        foreach (self::PROFILE_METADATA_FILES as $relName) {
            $candidate = $root . '/profiles/' . $profile . '/sql/' . $relName;
            if (is_file($candidate)) {
                $files[] = $candidate;
            }
        }

        $moduleDataset = $this->datasetResolver->resolveModuleDatasets($root, $profile);
        $files = array_merge(
            $files,
            MetadataWorkloadIsolationRepairer::filterCompatibleModuleMetas(
                $moduleDataset['metas'],
                $root,
                $profile,
                !$this->hasCustomDatasetResolver
            )
        );

        $overlaySqlFiles = glob($root . '/extensions/*/overlay/sql/' . $profile . '/*.sql') ?: [];
        natsort($overlaySqlFiles);
        foreach ($overlaySqlFiles as $overlayFile) {
            $lowerBase = strtolower(basename($overlayFile));
            if (is_file($overlayFile) && !str_starts_with($lowerBase, '01_') && !str_contains($lowerBase, 'schema')) {
                $files[] = $overlayFile;
            }
        }

        return $files;
    }

    /** @param array<string, bool> $existingTables */
    private function applyMetadataFile(
        string $filePath,
        string $prefix,
        string $driver,
        array $existingTables,
    ): int {
        $rawSql = $this->readFileQuietly($filePath);
        if (trim($rawSql) === '') {
            return 0;
        }

        $isProfileSql = str_contains(str_replace('\\', '/', $filePath), '/profiles/');
        $statements = SqlStatementSplitter::split(SqlStatementSplitter::cleanComments($rawSql));
        $applied = 0;

        foreach ($statements as $stmt) {
            $transformed = $this->prefixTransformer->transform($stmt, $prefix);
            $rewritten = $this->rewriteMetadataStatement($transformed, $driver, $isProfileSql);
            if ($rewritten === null) {
                continue;
            }
            $targetTable = $this->extractTargetTable($rewritten);
            if ($targetTable === null || !isset($existingTables[$targetTable])) {
                continue;
            }
            TierDmlPrefixGuard::assertAllowed($rewritten, $prefix, basename($filePath));
            $applied += $this->executeAffected($rewritten);
        }

        return $applied;
    }

    private function readFileQuietly(string $filePath): string
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            return '';
        }
        set_error_handler(static fn(): bool => true);
        try {
            $raw = file_get_contents($filePath);
        } finally {
            restore_error_handler();
        }

        return is_string($raw) ? $raw : '';
    }

    private function rewriteMetadataStatement(string $sql, string $driver, bool $isProfileSql = true): ?string
    {
        $trimmed = trim($sql);
        if (preg_match('/^\s*UPDATE\s+`?(\w+_core_(?:module|field)_records)`?\b/i', $trimmed, $um) === 1
            && \App\Core\Tier\Domain\Service\TierRegistry::extractTablePrefix($um[1]) !== null
        ) {
            return $driver === 'sqlite' ? str_replace("\\'", "''", $trimmed) : $trimmed;
        }
        if (preg_match('/^\s*INSERT\s+(?:IGNORE\s+)?INTO\s+`?(\w+)`?/i', $trimmed, $m) !== 1) {
            return null;
        }

        $table = strtolower($m[1]);
        $hasOnDuplicate = preg_match('/\s+ON\s+DUPLICATE\s+KEY\s+UPDATE\s+/is', $trimmed) === 1;
        if ($driver !== 'sqlite' && $hasOnDuplicate && $this->isUpsertableCatalogTable($table, $isProfileSql)) {
            $rewritten = $trimmed;
        } else {
            $stripped = (string) preg_replace('/\s+ON\s+DUPLICATE\s+KEY\s+UPDATE\s+.*$/is', '', $trimmed);
            $ignoreVerb = $driver === 'sqlite' ? 'INSERT OR IGNORE INTO ' : 'INSERT IGNORE INTO ';
            $rewritten = (string) preg_replace('/^\s*INSERT\s+(?:IGNORE\s+)?INTO\s+/i', $ignoreVerb, trim($stripped));
        }

        return $driver === 'sqlite' ? str_replace("\\'", "''", $rewritten) : $rewritten;
    }

    private function isUpsertableCatalogTable(string $tableName, bool $isProfileSql = true): bool
    {
        $prefix = \App\Core\Tier\Domain\Service\TierRegistry::extractTablePrefix($tableName);
        $suffix = $prefix !== null ? substr($tableName, strlen($prefix)) : $tableName;
        $allowed = $isProfileSql ? self::UPSERTABLE_METADATA_SUFFIXES : self::MODULE_SAFE_UPSERT_SUFFIXES;

        return in_array($suffix, $allowed, true);
    }

    private function extractTargetTable(string $sql): ?string
    {
        $pattern = '/^(?:INSERT\s+(?:(?:OR\s+)?IGNORE\s+)?INTO|UPDATE)\s+`?(\w+)`?/i';
        if (preg_match($pattern, $sql, $m) !== 1) {
            return null;
        }

        return strtolower($m[1]);
    }

    private function executeAffected(string $sql): int
    {
        try {
            $affected = $this->pdo->exec($sql);

            return $affected === false ? 0 : $affected;
        } catch (PDOException $e) {
            error_log('MetadataCatalogSyncService SQL error: ' . $e->getMessage());

            return 0;
        }
    }

    /** @return array<string, bool> */
    private function fetchExistingTables(string $driver): array
    {
        $query = $driver === 'sqlite'
            ? "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"
            : 'SHOW TABLES';
        $stmt = $this->pdo->query($query);
        if ($stmt === false) {
            return [];
        }

        $tables = [];
        while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
            if (is_array($row) && isset($row[0]) && is_string($row[0]) && $row[0] !== '') {
                $tables[strtolower($row[0])] = true;
            }
        }

        return $tables;
    }
}
