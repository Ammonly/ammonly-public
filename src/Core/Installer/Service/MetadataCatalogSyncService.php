<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cache\Service\RuntimeCachePurgerService;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Installer\PostInstall\{
    BuiltInApiAccountsPostInstallHook,
    ProfilePermissionsPostInstallHook,
    TierApiMethodsPostInstallHook,
    TierUiPluginsBaselineSeeder,
};
use App\Core\Tier\Domain\{Model\AppTier, Service\TierRegistry};
use App\Core\Updater\Security\KeyRing\KeyRingRotationService;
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
        '03_settings.sql', '05_modules.sql', '05_a_modules_core.sql', '05_b_modules_domain.sql',
        '06_menu.sql', '07_widgets.sql', '07_layout_widgets.sql',
        '08_mail_templates.sql', '09_picklists.sql', '09_transactional_mail_templates.sql',
        '10_picklist_values.sql', '10_a_picklist_values_core.sql', '10_b_picklist_values_domain.sql',
        '10c_picklist_semantics.sql', '66_actions.sql',
    ];
    /** @var list<string> */
    private const array UPSERTABLE_METADATA_SUFFIXES = [
        'core_picklist_records', 'core_picklist_value_records', 'core_action_records',
        'core_widget_records', 'core_record_widget_records', 'core_relation_record_widget_records',
        'core_record_view_records', 'core_layout_widgets',
    ];
    /** @var list<string> */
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
     * @return array{
     *     tiers_synced: int, files_scanned: int, statements_applied: int, repairs_applied: int, cache_cleared: int
     * }
     */
    public function synchronizeAll(bool $purgeCache = true): array
    {
        return $this->sync(null, $purgeCache);
    }

    /**
     * @return array{
     *     tiers_synced: int, files_scanned: int, statements_applied: int, repairs_applied: int, cache_cleared: int
     * }
     */
    public function sync(?string $onlyProfile = null, bool $purgeCache = true): array
    {
        KeyRingRotationService::bootstrapLegacyPreTufKeyring($this->projectRoot);
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $this->healTierTableGrantsIfMysql($driver);
        $existingTables = $this->fetchExistingTables($driver);
        $targets = $this->resolveTargets($onlyProfile, $existingTables);
        $summary = ['tiers_synced' => 0, 'files_scanned' => 0, 'statements_applied' => 0,
            'repairs_applied' => 0, 'cache_cleared' => 0];

        foreach ($targets as $profile => $tierConfig) {
            $prefix = $tierConfig['prefix'];
            $stats = $this->syncSingleTier($profile, $prefix, $driver, $existingTables);
            $summary['repairs_applied'] += $this->upsertCustomTiersPicklist191($prefix, $existingTables);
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
        $summary['repairs_applied'] += (new SystemVersionBaselineRepairService())
            ->repairAllInstalledTiers($this->pdo, $this->projectRoot, $existingTables);
        foreach ($targets as $profile => $tierCfg) {
            $summary['cache_cleared'] += $this->purgeAndSeedTierApi($profile, $tierCfg, $existingTables, $purgeCache);
            if (isset($existingTables[$tierCfg['prefix'] . 'core_layout_widgets'])) {
                (new TierUiPluginsBaselineSeeder())->execute($this->pdo, $tierCfg['prefix'], $tierCfg, []);
            }
        }
        $reconciler->finalizeTierApiCatalogs($driver, $targets, $existingTables, $onlyProfile === null);
        $this->healTierTableGrantsIfMysql($driver);

        return $summary;
    }

    /** @param array<string, bool> $existingTables */
    private function upsertCustomTiersPicklist191(string $prefix, array $existingTables): int
    {
        [$pkTbl, $valTbl] = [$prefix . 'core_picklist_records', $prefix . 'core_picklist_value_records'];
        if (!isset($existingTables[$pkTbl], $existingTables[$valTbl])) {
            return 0;
        }
        [$qPk, $qVal] = [SqlIdentifierValidator::quote($pkTbl), SqlIdentifierValidator::quote($valTbl)];
        try {
            $added = 0;
            $cntStmt = $this->pdo->query("SELECT COUNT(*) FROM {$qPk} WHERE `id` = 191");
            $hasPicklist191 = $cntStmt !== false && (int) $cntStmt->fetchColumn() > 0;
            if ($hasPicklist191) {
                $chk = $this->pdo->prepare("SELECT `id` FROM {$qVal} WHERE `picklist_id` = 191 AND `value` = :v");
                $ins = $this->pdo->prepare("INSERT INTO {$qVal} (`picklist_id`, `value`, `label`, `sort_order`, "
                    . "`color`, `icon_class`, `is_default`, `is_active`, `created_by`, `owner`) VALUES "
                    . "(191, :v, :l, :s, 'azure', 'bi bi-layers', 0, 1, 1, 1)");
                foreach (TierRegistry::all($this->projectRoot) as $desc) {
                    $chk->execute([':v' => $desc->name]);
                    if ($chk->fetchColumn() === false) {
                        $ins->execute([':v' => $desc->name, ':l' => $desc->label, ':s' => $desc->id * 10]);
                        $added += $ins->rowCount();
                    }
                }
            }
            return $added;
        } catch (PDOException $e) {
            error_log('MetadataCatalogSyncService picklist 191 upsert skipped: ' . $e->getMessage());
            return 0;
        }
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
        string $profile, array $tierConfig, array $existingTables, bool $purgeCache,
    ): int {
        $tier = AppTier::tryFromProfile($profile);
        if ($tier === null) {
            return 0;
        }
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
        foreach (TierRegistry::all($this->projectRoot) as $profile => $desc) {
            $hasMod = isset($existingTables[$desc->prefix . 'core_module_records']);
            if (($filter !== null && $profile !== $filter) || !$hasMod) {
                continue;
            }
            $targets[$profile] = [
                'id' => $desc->id, 'name' => $desc->name, 'prefix' => $desc->prefix, 'label' => $desc->label,
            ];
        }

        return $targets;
    }

    /**
     * @param array<string, bool> $existingTables
     * @return array{files: int, applied: int, repairs: int}
     */
    private function syncSingleTier(string $profile, string $prefix, string $driver, array $existingTables): array
    {
        $sqlFiles = $this->collectTierSqlFiles($profile);
        $applied = 0;
        foreach ($sqlFiles as $filePath) {
            $applied += $this->applyMetadataFile($filePath, $prefix, $driver, $existingTables);
        }

        return ['files' => count($sqlFiles), 'applied' => $applied,
            'repairs' => $this->repairer->repairTier($prefix, $driver, $existingTables)];
    }

    /** @return list<string> */
    private function collectTierSqlFiles(string $profile): array
    {
        $root = rtrim(str_replace('\\', '/', $this->projectRoot), '/');
        $files = [];
        $desc = TierRegistry::descriptor($profile, $root);
        $sqlDirs = array_unique(array_filter([
            $root . '/profiles/' . $profile . '/sql',
            $desc !== null && $desc->sqlDir !== '' ? ($root . '/' . ltrim($desc->sqlDir, '/')) : '',
        ]));
        foreach ($sqlDirs as $sqlDir) {
            foreach (self::PROFILE_METADATA_FILES as $relName) {
                if (is_file($sqlDir . '/' . $relName)) {
                    $files[] = $sqlDir . '/' . $relName;
                }
            }
        }
        $moduleDataset = $this->datasetResolver->resolveModuleDatasets($root, $profile);
        $files = array_merge($files, MetadataWorkloadIsolationRepairer::filterCompatibleModuleMetas(
            $moduleDataset['metas'], $root, $profile, !$this->hasCustomDatasetResolver
        ));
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
    private function applyMetadataFile(string $filePath, string $prefix, string $driver, array $existingTables): int
    {
        $rawSql = $this->readFileQuietly($filePath);
        if (trim($rawSql) === '') {
            return 0;
        }
        $isProfileSql = str_contains(str_replace('\\', '/', $filePath), '/profiles/');
        $applied = 0;
        foreach (SqlStatementSplitter::split(SqlStatementSplitter::cleanComments($rawSql)) as $stmt) {
            $rewritten = $this->rewriteMetadataStatement(
                $this->prefixTransformer->transform($stmt, $prefix), $driver, $isProfileSql
            );
            $targetTable = $rewritten !== null ? $this->extractTargetTable($rewritten) : null;
            if ($rewritten === null || $targetTable === null || !isset($existingTables[$targetTable])) {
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
            && $this->extractRegisteredTablePrefix($um[1]) !== null
        ) {
            return $driver === 'sqlite' ? str_replace("\\'", "''", $trimmed) : $trimmed;
        }
        if (preg_match('/^\s*INSERT\s+(?:IGNORE\s+)?INTO\s+`?(\w+)`?/i', $trimmed, $m) !== 1) {
            return null;
        }
        $table = strtolower($m[1]);
        $hasOnDup = preg_match('/\s+ON\s+DUPLICATE\s+KEY\s+UPDATE\s+/is', $trimmed) === 1;
        if ($driver !== 'sqlite' && $hasOnDup && $this->isUpsertableCatalogTable($table, $isProfileSql)) {
            $rewritten = $trimmed;
        } else {
            $stripped = (string) preg_replace('/\s+ON\s+DUPLICATE\s+KEY\s+UPDATE\s+.*$/is', '', $trimmed);
            $verb = $driver === 'sqlite' ? 'INSERT OR IGNORE INTO ' : 'INSERT IGNORE INTO ';
            $rewritten = (string) preg_replace('/^\s*INSERT\s+(?:IGNORE\s+)?INTO\s+/i', $verb, trim($stripped));
        }

        return $driver === 'sqlite' ? str_replace("\\'", "''", $rewritten) : $rewritten;
    }

    private function isUpsertableCatalogTable(string $tableName, bool $isProfileSql = true): bool
    {
        $prefix = $this->extractRegisteredTablePrefix($tableName);
        $suffix = $prefix !== null ? substr($tableName, strlen($prefix)) : $tableName;
        if (
            !$isProfileSql
            && $prefix === 'p_'
            && ($suffix === 'core_picklist_records' || $suffix === 'core_picklist_value_records')
        ) {
            return true;
        }
        $allow = $isProfileSql ? self::UPSERTABLE_METADATA_SUFFIXES : self::MODULE_SAFE_UPSERT_SUFFIXES;

        return in_array($suffix, $allow, true);
    }

    private function extractRegisteredTablePrefix(string $tableName): ?string
    {
        return TierRegistry::extractTablePrefix($tableName, $this->projectRoot);
    }

    private function extractTargetTable(string $sql): ?string
    {
        $pattern = '/^(?:INSERT\s+(?:(?:OR\s+)?IGNORE\s+)?INTO|UPDATE)\s+`?(\w+)`?/i';

        return preg_match($pattern, $sql, $m) === 1 ? strtolower($m[1]) : null;
    }

    private function executeAffected(string $sql): int
    {
        try {
            return (int) ($this->pdo->exec($sql) ?: 0);
        } catch (PDOException $e) {
            error_log('MetadataCatalogSyncService SQL error: ' . $e->getMessage());

            return 0;
        }
    }

    /** @return array<string, bool> */
    private function fetchExistingTables(string $driver): array
    {
        $stmt = $this->pdo->query($driver === 'sqlite'
            ? "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'" : 'SHOW TABLES');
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
