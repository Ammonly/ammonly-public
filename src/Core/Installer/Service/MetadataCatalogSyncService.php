<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cache\Service\RuntimeCachePurgerService;
use App\Core\Installer\PostInstall\BuiltInApiAccountsPostInstallHook;
use App\Core\Installer\PostInstall\ProfilePermissionsPostInstallHook;
use App\Core\Installer\PostInstall\TierApiMethodsPostInstallHook;
use App\Core\Installer\PostInstall\TierUiPluginsBaselineSeeder;
use App\Core\Plugin\Infrastructure\Persistence\SqlPluginPicklistSynchronizer;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Updater\Security\KeyRing\KeyRingRotationService;
use App\Core\Updater\Service\CustomOriginMetadataGuard;
use App\Core\Updater\Service\SystemVersionBaselineRepairService;
use Exception;
use InvalidArgumentException;
use PDO;
use PDOException;

/** Non-invasive declarative metadata synchronization service for live and upgraded instances. */
final class MetadataCatalogSyncService
{
    /** @var list<string> */
    private const array PROFILE_METADATA_FILES = [
        '03_settings.sql', '03b_settings_comments.sql', '03b_settings_mail_and_dav.sql', '05_modules.sql',
        '05_a_modules_core.sql', '05_b_modules_domain.sql', '05b_module_capabilities.sql',
        '05c_module_ui_capabilities.sql', '06_menu.sql', '07_widgets.sql', '07_layout_widgets.sql',
        '08_mail_templates.sql', '09_picklists.sql', '09_transactional_mail_templates.sql',
        '10_picklist_values.sql', '10_a_picklist_values_core.sql', '10_b_picklist_values_domain.sql',
        '10c_picklist_semantics.sql', '11_data_mappings_and_prefixes.sql', '12_sync_profiles_seed.sql',
        '13_workflows_cron_and_templates.sql', '66_actions.sql',
    ];
    /** @var list<string> */
    private const array UPSERTABLE_METADATA_SUFFIXES = ['core_picklist_records', 'core_picklist_value_records',
        'core_action_records', 'core_widget_records', 'core_record_view_records', 'core_layout_widgets'];
    /** @var list<string> */
    private const array MODULE_SAFE_UPSERT_SUFFIXES = ['core_section_records', 'core_field_records',
        'core_line_item_field_records', 'core_widget_records', 'core_record_view_records', 'core_layout_widgets'];

    private readonly ProfilePermissionsPostInstallHook $permissionsHook;
    private readonly SqlPrefixTransformerService $prefixTransformer;
    private readonly ModuleDatasetResolver $datasetResolver;
    private readonly bool $hasCustomDatasetResolver;
    private readonly RetiredCoreTableGuard $retiredTableGuard;
    private readonly CustomOriginMetadataGuard $originGuard;
    /** @var list<string> */
    private array $lastPreservedRetiredTables = [];

    public function __construct(
        private readonly PDO $pdo, private readonly string $projectRoot,
        ?ProfilePermissionsPostInstallHook $permissionsHook = null,
        ?SqlPrefixTransformerService $prefixTransformer = null,
        ?ModuleDatasetResolver $datasetResolver = null, ?RetiredCoreTableGuard $retiredTableGuard = null,
    ) {
        $this->permissionsHook = $permissionsHook ?? new ProfilePermissionsPostInstallHook();
        $this->prefixTransformer = $prefixTransformer ?? new SqlPrefixTransformerService();
        $this->hasCustomDatasetResolver = $datasetResolver !== null;
        $this->datasetResolver = $datasetResolver ?? new ModuleDatasetResolver();
        $this->retiredTableGuard = $retiredTableGuard ?? new RetiredCoreTableGuard($pdo, $projectRoot);
        $this->originGuard = new CustomOriginMetadataGuard($pdo);
    }

    /** @return list<string> */
    public function getLastPreservedRetiredTables(): array { return $this->lastPreservedRetiredTables; }

    /** @return array<string, int> */
    public function synchronizeAll(bool $purgeCache = true): array { return $this->sync(null, $purgeCache); }

    /** @return array<string, int> */
    public function sync(?string $onlyProfile = null, bool $purgeCache = true): array
    {
        $this->lastPreservedRetiredTables = [];
        KeyRingRotationService::bootstrapLegacyPreTufKeyring($this->projectRoot);
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $this->healTierTableGrantsIfMysql($driver);
        $existingTables = $this->fetchExistingTables();
        $targets = $this->resolveTargets($onlyProfile, $existingTables);
        $summary = ['tiers_synced' => 0, 'files_scanned' => 0, 'statements_applied' => 0,
            'repairs_applied' => 0, 'cache_cleared' => 0];

        $toggleFk = $driver === 'mysql' && !$this->pdo->inTransaction();
        if ($toggleFk) { $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0;'); }
        try {
            foreach ($targets as $profile => $tierConfig) {
                $prefix = $tierConfig['prefix'];
                $stats = $this->syncSingleTier($profile, $prefix, $driver, $existingTables);
                $summary['repairs_applied'] += (new WorkloadDictionarySqlApplier($this->pdo))
                    ->upsertCustomTiersPicklist191($prefix, $this->projectRoot, $existingTables);
                $this->permissionsHook->execute($this->pdo, $prefix, $tierConfig, []);
                $hasVt = isset($existingTables[$prefix . 'core_view_template_records']);
                if (!$this->hasCustomDatasetResolver && $hasVt) {
                    $extOpts = ['_defer_physical_sync' => true, 'quiet' => true];
                    (new ExtensionRecordInstallerService($this->projectRoot))
                        ->installForTier($this->pdo, $profile, $prefix, $extOpts);
                }
                $summary['tiers_synced']++;
                $summary['files_scanned'] += $stats['files'];
                $summary['statements_applied'] += $stats['applied'];
                $summary['repairs_applied'] += $stats['repairs'];
            }
        } finally {
            if ($toggleFk) { $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1;'); }
        }
        $existingTables = $this->fetchExistingTables();
        $reconciler = new MetadataCrossTierReconciler($this->pdo, $this->projectRoot);
        $hasPanelCatalog = isset($existingTables[AppTier::panel()->coreTable('module_records')]);
        if ($onlyProfile === null || !$hasPanelCatalog) {
            $summary['repairs_applied'] += $reconciler->reconcile($driver, $existingTables);
        }
        $summary['repairs_applied'] += (new SystemVersionBaselineRepairService())
            ->repairAllInstalledTiers($this->pdo, $this->projectRoot, $existingTables);
        foreach ($targets as $profile => $tierCfg) {
            $summary['cache_cleared'] += $this->purgeAndSeedTierApi($profile, $tierCfg, $existingTables, $purgeCache);
            if (isset($existingTables[$tierCfg['prefix'] . 'core_widget_records']) && $driver !== 'sqlite') {
                \App\Core\Grid\Widget\Application\Service\ModuleWidgetAutoInstaller::install(
                    $this->pdo, $this->projectRoot, $profile, $tierCfg['prefix']
                );
            }
            if (isset($existingTables[$tierCfg['prefix'] . 'core_layout_widgets'])) {
                (new SqlPluginPicklistSynchronizer($this->pdo))
                    ->synchronizeForTier($this->projectRoot, $tierCfg['prefix'], $profile, $existingTables);
                (new TierUiPluginsBaselineSeeder())->execute($this->pdo, $tierCfg['prefix'], $tierCfg, []);
            }
        }
        $reconciler->finalizeTierApiCatalogs($driver, $targets, $existingTables, $onlyProfile === null);
        WorkloadDictionarySqlApplier::applyPostSyncProfileCapabilities($this->pdo, $this->projectRoot, $onlyProfile);
        $this->healTierTableGrantsIfMysql($driver);
        return $summary;
    }

    private function healTierTableGrantsIfMysql(string $driver): void
    {
        if ($driver !== 'mysql' || $this->pdo->inTransaction()) { return; }
        try {
            (new TierDatabasePrivilegeProvisioner($this->projectRoot))
                ->grantMissingTablePrivilegesToExistingTierUsers($this->pdo);
        } catch (Exception $e) { error_log('MetadataCatalogSyncService grant self-heal skipped: ' . $e->getMessage()); }
    }

    /** @param array{id: int, name: string, prefix: string, label: string} $tierConfig */
    private function purgeAndSeedTierApi(
        string $profile, array $tierConfig, array $existingTables, bool $purgeCache,
    ): int {
        $tier = AppTier::tryFromProfile($profile);
        if ($tier === null) { return 0; }
        $removed = $purgeCache
            ? RuntimeCachePurgerService::purgeTier($this->projectRoot, $tier, false, false)['removed_files'] : 0;
        $prefix = $tierConfig['prefix'];
        if (isset($existingTables[$prefix . 'core_api_key_records'])) {
            (new BuiltInApiAccountsPostInstallHook())->execute($this->pdo, $prefix, $tierConfig, []);
        }
        if (isset($existingTables[$prefix . 'core_api_methods'])) {
            (new TierApiMethodsPostInstallHook())->execute($this->pdo, $prefix, $tierConfig, []);
        }
        return $removed;
    }

    /** @return array<string, array{id: int, name: string, prefix: string, label: string}> */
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
        foreach (TierRegistry::all($this->projectRoot) as $profile => $desc) {
            if (($filter === null || $profile === $filter)
                && isset($existingTables[$desc->prefix . 'core_module_records'])
            ) {
                $targets[$profile] = [
                    'id' => $desc->id, 'name' => $desc->name, 'prefix' => $desc->prefix, 'label' => $desc->label,
                ];
            }
        }
        return $targets;
    }

    /** @param array<string, bool> $existingTables @return array{files: int, applied: int, repairs: int} */
    private function syncSingleTier(string $profile, string $prefix, string $driver, array &$existingTables): array
    {
        $root = rtrim(str_replace('\\', '/', $this->projectRoot), '/');
        $catalogReconciler = new RetiredCoreCatalogReconciler($this->pdo, $this->projectRoot);
        $tierRepairs = $catalogReconciler->reconcileRetiredModules(
            $prefix, $driver, $existingTables, $this->lastPreservedRetiredTables
        );
        $customSnapshot = $this->originGuard->snapshotCustomRows($prefix, $existingTables);
        $dataset = $this->datasetResolver->resolveModuleDatasets($root, $profile);
        $moduleSqlFiles = $this->collectModuleSqlFiles($root, $profile, $dataset['metas']);
        $profileSqlFiles = array_merge(
            $this->collectProfileBaseMetadataFiles($root, $profile),
            $this->collectOverlayMetadataFiles($root, $profile)
        );
        $allSqlFiles = array_merge($profileSqlFiles, $moduleSqlFiles);
        $applied = 0;
        foreach ($allSqlFiles as $filePath) {
            $applied += $this->applyMetadataFile($filePath, $prefix, $driver, $existingTables);
        }
        $applier = new WorkloadDictionarySqlApplier($this->pdo);
        $panelDictionaries = (new HostedModulePicklistSqlResolver($this->projectRoot))
            ->resolve($prefix, $existingTables, $allSqlFiles);
        $applied += $applier->apply($panelDictionaries, $prefix, $driver, $existingTables);
        $applied += $applier->applySynthesizedMetas($dataset['synthesized_metas'], $prefix, $driver, $existingTables);
        $tierRepairs += $applier->syncCoreManifestAssetsAndPicklists(
            $prefix, $profile, $this->projectRoot, $existingTables
        );
        $this->originGuard->restoreAndStampOrigin($prefix, $customSnapshot, $existingTables, 'core');
        if (isset($existingTables[$prefix . 'core_action_records'])) {
            $this->executeAffected(
                "DELETE FROM `{$prefix}core_action_records` WHERE TRIM(`name`) = '' AND `is_system` = 0"
            );
        }
        $tierRepairs += $catalogReconciler->reconcileRetiredSystemPicklists($prefix, $existingTables);
        $tierRepairs += $this->retiredTableGuard->reconcileTier(
            $prefix, $existingTables, $this->lastPreservedRetiredTables
        );

        return ['files' => count($allSqlFiles), 'applied' => $applied, 'repairs' => $tierRepairs];
    }

    /** @param list<string> $moduleMetas @return list<string> */
    private function collectModuleSqlFiles(string $root, string $profile, array $moduleMetas): array
    {
        $files = WorkloadCompatibleModuleMetaFilter::filterCompatibleModuleMetas(
            $moduleMetas, $root, $profile, !$this->hasCustomDatasetResolver
        );
        return $this->hasCustomDatasetResolver ? $files : array_values(array_unique(array_merge(
            $files, HostedModulePicklistSqlResolver::resolveWorkloadModuleFieldFiles($root, $profile)
        )));
    }

    private function collectProfileBaseMetadataFiles(string $root, string $profile): array
    {
        $desc = TierRegistry::descriptor($profile, $root);
        $sqlDirs = array_unique(array_filter([
            $root . '/profiles/' . $profile . '/sql',
            $desc !== null && $desc->sqlDir !== '' ? ($root . '/' . ltrim($desc->sqlDir, '/')) : '',
        ]));
        $files = [];
        foreach ($sqlDirs as $sqlDir) {
            foreach (self::PROFILE_METADATA_FILES as $relName) {
                if (is_file($candidate = $sqlDir . '/' . $relName)) { $files[] = $candidate; }
            }
        }
        return $files;
    }
    /** @return list<string> */
    private function collectOverlayMetadataFiles(string $root, string $profile): array
    {
        $overlaySqlFiles = glob($root . '/extensions/*/overlay/sql/' . $profile . '/*.sql') ?: [];
        natsort($overlaySqlFiles);
        return array_values(array_filter($overlaySqlFiles, static fn(string $f): bool => is_file($f)
            && !str_starts_with(strtolower(basename($f)), '01_') && !str_contains(strtolower(basename($f)), 'schema')));
    }
    /** @param array<string, bool> $existingTables */
    private function applyMetadataFile(string $filePath, string $prefix, string $driver, array $existingTables): int
    {
        $rawSql = $this->readFileQuietly($filePath);
        if (trim($rawSql) === '') { return 0; }
        $normPath = str_replace('\\', '/', $filePath);
        $isProfileSql = str_contains($normPath, '/profiles/');
        $missingOnly = str_contains($normPath, '/Cms/Start/Pages/Infrastructure/Sql/')
            || str_contains($normPath, '/Shop/Pages/Infrastructure/Sql/')
            || str_contains($normPath, '/Panel/Automation/Cron/Infrastructure/Sql/02_metadata.sql')
            || str_contains($normPath, '/Panel/Automation/Queue/Infrastructure/Sql/02_metadata.sql')
            || str_ends_with($normPath, '/02_metadata_cron_queue.sql');
        [$applied, $isPanel] = [0, $prefix === AppTier::panel()->prefix()];
        foreach (SqlStatementSplitter::split(SqlStatementSplitter::cleanComments($rawSql)) as $stmt) {
            $boundSql = $isPanel ? $stmt : $this->prefixTransformer->transform($stmt, $prefix);
            $rewritten = $this->rewriteMetadataStatement($boundSql, $driver, $isProfileSql, $missingOnly);
            $targetTable = $rewritten !== null ? $this->extractTargetTable($rewritten) : null;
            if ($rewritten !== null && $targetTable !== null
                && str_starts_with($targetTable, $prefix) && isset($existingTables[$targetTable])
            ) {
                TierDmlPrefixGuard::assertAllowed($rewritten, $prefix, basename($filePath));
                $guarded = $this->originGuard->protectStatement($rewritten, $targetTable, $driver);
                $applied += $this->executeAffected($guarded);
            }
        }
        return $applied;
    }

    private function readFileQuietly(string $filePath): string
    {
        if (!is_file($filePath) || !is_readable($filePath)) { return ''; }
        set_error_handler(static fn(): bool => true);
        try { $raw = file_get_contents($filePath); } finally { restore_error_handler(); }
        return is_string($raw) ? $raw : '';
    }

    private function rewriteMetadataStatement(
        string $sql, string $driver, bool $isProfileSql = true, bool $missingOnly = false,
    ): ?string {
        $trimmed = trim($sql);
        if ($this->isAllowedCatalogMutation($trimmed, $isProfileSql)) {
            return $this->formatForDriver($trimmed, $driver);
        }
        if (preg_match('/^\s*INSERT\s+(?:IGNORE\s+)?INTO\s+`?(\w+)`?/i', $trimmed, $m) !== 1) {
            return null;
        }
        $targetTbl = strtolower($m[1]);
        $hasOnDup = !$missingOnly && preg_match('/\s+ON\s+DUPLICATE\s+KEY\s+UPDATE\s+/is', $trimmed) === 1;
        $syncModOwner = $driver !== 'sqlite' && $hasOnDup && !$isProfileSql
            && str_starts_with($targetTbl, AppTier::panel()->prefix())
            && str_ends_with($targetTbl, 'core_picklist_records')
            && preg_match('/`?module_id`?\s*=\s*VALUES\s*\(\s*`?module_id`?\s*\)/i', $trimmed) === 1;
        $syncCronClass = $driver !== 'sqlite' && $hasOnDup && $isProfileSql
            && str_ends_with($targetTbl, 'mod_cron_records')
            && preg_match('/`?command_class`?\s*=\s*VALUES\s*\(\s*`?command_class`?\s*\)/i', $trimmed) === 1;
        $stripped = trim((string) preg_replace('/\s+ON\s+DUPLICATE\s+KEY\s+UPDATE\s+.*$/is', '', $trimmed));
        $verb = $driver === 'sqlite' ? 'INSERT OR IGNORE INTO ' : 'INSERT IGNORE INTO ';
        $rewritten = match (true) {
            $driver !== 'sqlite' && $hasOnDup && $this->isUpsertableCatalogTable($targetTbl, $isProfileSql) => $trimmed,
            $syncModOwner => preg_replace('/^\s*INSERT\s+(?:IGNORE\s+)?INTO\s+/i', 'INSERT INTO ', $stripped)
                . ' ON DUPLICATE KEY UPDATE `module_id` = VALUES(`module_id`)',
            $syncCronClass => preg_replace('/^\s*INSERT\s+(?:IGNORE\s+)?INTO\s+/i', 'INSERT INTO ', $stripped)
                . ' ON DUPLICATE KEY UPDATE `command_class` = VALUES(`command_class`)',
            default => (string) preg_replace('/^\s*INSERT\s+(?:IGNORE\s+)?INTO\s+/i', $verb, $stripped),
        };
        return $this->formatForDriver($rewritten, $driver);
    }

    private function isAllowedCatalogMutation(string $trimmed, bool $isProfileSql): bool
    {
        $delRx = '/^\s*DELETE\s+FROM\s+`?(\w+_core_(?:module|section|field|filter|'
            . 'picklist_value|record_view|menu)_records)`?\s+WHERE\s+\S/is';
        if (preg_match($delRx, $trimmed, $dm) === 1) {
            return TierRegistry::extractTablePrefix($dm[1], $this->projectRoot) !== null;
        }
        $target = $this->matchAllowedCatalogUpdateTable($trimmed, $isProfileSql);

        return $target !== null && TierRegistry::extractTablePrefix($target, $this->projectRoot) !== null;
    }

    private function matchAllowedCatalogUpdateTable(string $trimmed, bool $isProfileSql): ?string
    {
        $updCoreRx = '/^\s*UPDATE\s+`?(\w+_core_(?:module|section|field|picklist)_records)`?\b/i';
        if (($isProfileSql && preg_match('/^\s*UPDATE\s+`?(\w+_core_menu_records)`?\b/i', $trimmed, $um) === 1)
            || preg_match($updCoreRx, $trimmed, $um) === 1
        ) {
            return $um[1];
        }
        $isSafePkv = preg_match('/^\s*UPDATE\s+`?(\w+_core_picklist_value_records)`?\b/i', $trimmed, $um) === 1
            && preg_match('/\b(?:locks_record_edit|short_code)\b/i', $trimmed) === 1
            && preg_match('/`?(?:label|color|icon_class)`?\s*=/i', $trimmed) !== 1;
        return $isSafePkv ? $um[1] : null;
    }

    private function formatForDriver(string $sql, string $driver): string
    {
        return $driver === 'sqlite' ? str_replace("\\'", "''", $sql) : $sql;
    }
    private function isUpsertableCatalogTable(string $tableName, bool $isProfileSql = true): bool
    {
        $prefix = TierRegistry::extractTablePrefix($tableName, $this->projectRoot);
        $suffix = $prefix !== null ? substr($tableName, strlen($prefix)) : $tableName;
        $isPicklistSync = !$isProfileSql
            && ($suffix === 'core_picklist_records' || $suffix === 'core_picklist_value_records');
        $allow = $isProfileSql ? self::UPSERTABLE_METADATA_SUFFIXES : self::MODULE_SAFE_UPSERT_SUFFIXES;
        return $isPicklistSync || in_array($suffix, $allow, true);
    }
    private function extractTargetTable(string $sql): ?string
    {
        $rx = '/^(?:INSERT\s+(?:(?:OR\s+)?IGNORE\s+)?INTO|UPDATE|DELETE\s+FROM)\s+`?(\w+)`?/i';
        return preg_match($rx, $sql, $m) === 1 ? strtolower($m[1]) : null;
    }
    private function executeAffected(string $sql): int
    {
        try { return (int) ($this->pdo->exec($sql) ?: 0); } catch (PDOException $e) {
            error_log('MetadataCatalogSyncService SQL error: ' . $e->getMessage());
            return 0;
        }
    }

    /** @return array<string, bool> */
    private function fetchExistingTables(): array
    {
        $names = \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::listTables($this->pdo);
        $tables = [];
        foreach ($names as $name) {
            if ($name !== '') {
                $tables[strtolower($name)] = true;
            }
        }

        return $tables;
    }
}
