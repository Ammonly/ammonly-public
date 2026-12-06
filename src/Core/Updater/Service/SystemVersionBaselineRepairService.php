<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Installer\Service\InstallerReleaseVersionResolver;
use App\Core\Installer\Service\TierCatalogTableSyncHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Updater\Domain\Repository\SystemVersionRepositoryInterface;
use App\Core\Updater\Infrastructure\Repository\SqlSystemVersionRepository;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use Exception;
use PDO;
use PDOException;

/**
 * Self-heals missing per-tier `initial_install` version records, normalizes tier profiles,
 * reconciles co-hosted release history, and migrates `system_updates` into the `About` menu group.
 */
final readonly class SystemVersionBaselineRepairService
{
    private const string SAFE_SEMVER_REGEX = '/\A\d+\.\d+\.\d+(?:-[\w.-]+)?\z/';
    private const string VER_TABLE_SUFFIX = 'core_system_version';
    private const string OP_INITIAL_INSTALL = 'initial_install';
    private const string STATUS_INSTALLED = 'installed';
    private const string COL_INSTALLED_AT = 'installed_at';

    /** @param array<string, bool>|null $existingTables */
    public function repairAllInstalledTiers(PDO $pdo, string $projectRoot, ?array $existingTables = null): int
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        TierCatalogTableSyncHelper::resetMemoryState();
        $schemaMap = array_change_key_case(TierCatalogTableSyncHelper::loadTableColumnsMap($pdo, $driver), CASE_LOWER);
        $tables = $existingTables ?? array_fill_keys(array_keys($schemaMap), true);
        $menuTable = AppTier::panel()->menuTable();
        $panelVerTable = AppTier::panel()->coreTable('system_version');
        $panelPrefix = AppTier::panel()->prefix();
        $repairs = $this->repairUpdatesMenuPlacement($pdo, $tables, $schemaMap[$menuTable] ?? []);
        $coHosted = self::resolveCoHostedTierPrefixes($pdo, $projectRoot, $tables);

        foreach (TierRegistry::all($projectRoot) as $profile => $desc) {
            $prefix = $desc->prefix;
            $verTable = $prefix . self::VER_TABLE_SUFFIX;
            $installed = $prefix === $panelPrefix
                || isset($tables[$prefix . 'core_module_records'])
                || isset($tables[$prefix . 'core_settings_records']);
            if (!isset($tables[$verTable]) || !$installed) {
                continue;
            }
            $repairs += $this->normalizeTierProfileColumn($pdo, $verTable, $profile);
            if ($this->ensureInitialInstallBaseline($pdo, $projectRoot, $prefix, $profile, false, $tables)) {
                $repairs++;
            }
            if ($prefix !== $panelPrefix && in_array($prefix, $coHosted, true) && isset($tables[$panelVerTable])) {
                $repairs += $this->reconcileCoHostedReleasesFromPanel($pdo, $projectRoot, $prefix, $profile);
            }
        }

        return $repairs;
    }

    /** @param array<string, bool>|null $knownTables */
    public function ensureInitialInstallBaseline(
        PDO $pdo, string $projectRoot, string $prefix, string $profile,
        bool $isFreshInstall = false, ?array $knownTables = null,
    ): bool {
        $verTable = $prefix . self::VER_TABLE_SUFFIX;
        $tables = $knownTables ?? self::loadLowerTableSet($pdo);
        if (!SqlIdentifierValidator::isValid($verTable) || !isset($tables[strtolower($verTable)])
            || self::hasInitialInstallRow($pdo, $verTable)
        ) {
            return false;
        }
        $earliestRow = $this->fetchEarliestRow($pdo, $verTable);
        $ver = $this->resolveBaselineVersion($pdo, $projectRoot, $prefix, $earliestRow, $isFreshInstall);
        $epoch = $isFreshInstall ? InstallerReleaseVersionResolver::resolveEpoch($projectRoot) : 1;
        $ts = self::resolveInitialInstallTimestamp($projectRoot, $pdo, $earliestRow);
        $msg = $isFreshInstall
            ? sprintf('Initial system installation completed (v%s).', $ver)
            : sprintf('Initial installation baseline (v%s) verified from instance metadata.', $ver);

        return (new SqlSystemVersionRepository($pdo, $prefix))->recordEntry([
            'version' => $ver, 'from_version' => null, 'epoch' => $epoch, 'operation_type' => self::OP_INITIAL_INSTALL,
            'status' => self::STATUS_INSTALLED, 'profile' => $profile, 'applied_by' => 'bin/install',
            'package_checksum' => InstallerReleaseVersionResolver::resolvePackageChecksum($projectRoot, $profile, $ver),
            self::COL_INSTALLED_AT => date('Y-m-d H:i:s', $ts),
            'execution_log' => [[
                'step' => self::OP_INITIAL_INSTALL, 'message' => $msg, 'timestamp' => date('c', $ts),
            ]],
        ]) > 0;
    }

    public static function hasInitialInstallRow(PDO $pdo, string $verTable): bool
    {
        if (!SqlIdentifierValidator::isValid($verTable)) {
            return false;
        }
        try {
            $qTable = SqlIdentifierValidator::quote($verTable);
            $stmt = $pdo->query(
                "SELECT 1 FROM {$qTable} WHERE `operation_type` = 'initial_install' AND `special_access` = 1 LIMIT 1"
            );

            return $stmt !== false && $stmt->fetchColumn() !== false;
        } catch (PDOException $e) {
            error_log('[SystemVersionBaselineRepairService] Baseline check: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * @param array<string, bool> $tables
     * @param array<string, bool> $menuCols
     */
    public function repairUpdatesMenuPlacement(PDO $pdo, array $tables, array $menuCols): int
    {
        $menuTable = AppTier::panel()->menuTable();
        $hasMenu = isset($tables[$menuTable], $menuCols['parent_id'], $menuCols['module_name']);
        if (!$hasMenu || !isset($menuCols['sort_order'])) {
            return 0;
        }
        try {
            $chk = $pdo->query(
                "SELECT 1 FROM `{$menuTable}` WHERE `id` = 1200 AND `module_name` = 'group_about'"
            );
            if ($chk !== false && $chk->fetchColumn() !== false) {
                $stmt = $pdo->prepare(
                    "UPDATE `{$menuTable}` SET `parent_id` = 1200, `sort_order` = 30 "
                    . "WHERE `module_name` = 'system_updates' AND `parent_id` != 1200"
                );
                $stmt->execute();

                return $stmt->rowCount();
            }
        } catch (PDOException $e) {
            error_log('[SystemVersionBaselineRepairService] Menu repair: ' . $e->getMessage());
        }

        return 0;
    }

    /**
     * @param array<string, bool>|null $existingTables
     * @return list<string>
     */
    public static function resolveCoHostedTierPrefixes(
        ?PDO $pdo, string $projectRoot, ?array $existingTables = null,
    ): array {
        $installedCfg = self::readPhpConfigSafe(InstanceConfigPaths::installedFile($projectRoot));
        $rawList = is_array($installedCfg)
            ? ($installedCfg['installed_tiers'] ?? $installedCfg['installed_profiles'] ?? []) : [];
        $prefixes = [];
        foreach (is_array($rawList) ? $rawList : [] as $prof) {
            $desc = is_string($prof) ? TierRegistry::descriptor($prof, $projectRoot) : null;
            if ($desc !== null) {
                $prefixes[] = $desc->prefix;
            }
        }
        if ($prefixes !== [] || $pdo === null || $installedCfg === null) {
            return array_values(array_unique($prefixes));
        }
        $apiPath = InstanceConfigPaths::apiFile($projectRoot);
        $extTiers = (array) (self::readPhpConfigSafe($apiPath)['domains']['tiers'] ?? []);
        $tables = $existingTables ?? self::loadLowerTableSet($pdo);
        foreach (TierRegistry::all($projectRoot) as $profile => $desc) {
            $prefix = $desc->prefix;
            $hasExtUrl = is_string($extTiers[$profile] ?? null) && trim($extTiers[$profile]) !== '';
            $hasLocal = isset($tables[$prefix . self::VER_TABLE_SUFFIX], $tables[$prefix . 'core_module_records']);
            if (!$hasExtUrl && $hasLocal) {
                $prefixes[] = $prefix;
            }
        }

        return array_values(array_unique($prefixes));
    }

    /** @param array<string, mixed>|null $earliestExistingRow */
    public static function resolveInitialInstallTimestamp(
        string $projectRoot, ?PDO $pdo = null, ?array $earliestExistingRow = null,
    ): int {
        $panelRaw = $pdo !== null ? self::queryPanelBaselineColumn($pdo, self::COL_INSTALLED_AT) : null;
        $panelTs = $panelRaw !== null ? strtotime($panelRaw) : false;
        $panelValidTs = is_int($panelTs) && $panelTs > 0 ? $panelTs : null;
        $candidateTs = self::extractTimestampFromFiles($projectRoot) ?? $panelValidTs ?? time();
        $rawEarliest = is_array($earliestExistingRow)
            ? trim((string) ($earliestExistingRow[self::COL_INSTALLED_AT] ?? ''))
            : '';
        $earliestTs = $rawEarliest !== '' ? strtotime($rawEarliest) : false;

        return (is_int($earliestTs) && $earliestTs > 0 && $candidateTs >= $earliestTs)
            ? max(1, $earliestTs - 1)
            : $candidateTs;
    }

    private static function extractTimestampFromFiles(string $projectRoot): ?int
    {
        $installedFile = InstanceConfigPaths::installedFile($projectRoot);
        $loaded = self::readPhpConfigSafe($installedFile);
        $rawAt = is_array($loaded) ? ($loaded[self::COL_INSTALLED_AT] ?? null) : null;
        $parsed = is_string($rawAt) && trim($rawAt) !== '' ? strtotime(trim($rawAt)) : false;
        if (is_int($parsed) && $parsed > 0) {
            return $parsed;
        }
        $manifestPath = rtrim($projectRoot, '/\\') . '/manifest.json';
        foreach ([InstanceConfigPaths::securityFile($projectRoot), $installedFile, $manifestPath] as $path) {
            $mtime = (!is_link($path) && is_file($path))
                ? AtomicFileWriter::invokeFilesystem(static fn(): int|false => filemtime($path))
                : false;
            if (is_int($mtime) && $mtime > 0) {
                return $mtime;
            }
        }

        return null;
    }

    /** @param array<string, mixed>|null $earliestRow */
    private function resolveBaselineVersion(
        PDO $pdo, string $projectRoot, string $prefix, ?array $earliestRow, bool $isFreshInstall,
    ): string {
        if ($isFreshInstall && $earliestRow === null) {
            return InstallerReleaseVersionResolver::resolveVersion($projectRoot);
        }
        if (is_array($earliestRow)) {
            $fromVer = ltrim(trim((string) ($earliestRow['from_version'] ?? '')), 'vV');
            return preg_match(self::SAFE_SEMVER_REGEX, $fromVer) === 1
                ? $fromVer
                : SystemVersionRepositoryInterface::INITIAL_BASELINE_VERSION;
        }
        $panelVer = $prefix !== AppTier::panel()->prefix() ? self::queryPanelBaselineColumn($pdo, 'version') : null;
        $cleanPanel = $panelVer !== null ? ltrim($panelVer, 'vV') : '';
        $manifestData = self::readJsonFileSafe(rtrim($projectRoot, '/\\') . '/manifest.json');
        $fallbackVer = is_array($manifestData) && empty($manifestData['from_version'])
            ? InstallerReleaseVersionResolver::resolveVersion($projectRoot)
            : SystemVersionRepositoryInterface::INITIAL_BASELINE_VERSION;

        return preg_match(self::SAFE_SEMVER_REGEX, $cleanPanel) === 1 ? $cleanPanel : $fallbackVer;
    }

    private static function queryPanelBaselineColumn(PDO $pdo, string $column): ?string
    {
        $qCol = SqlIdentifierValidator::quote($column);
        $panelVerTable = AppTier::panel()->coreTable('system_version');
        try {
            $stmt = $pdo->query(
                "SELECT {$qCol} FROM `{$panelVerTable}` "
                . "WHERE `operation_type` = 'initial_install' AND `special_access` = 1 ORDER BY `id` ASC LIMIT 1"
            );
            $val = $stmt !== false ? $stmt->fetchColumn() : false;
            return is_string($val) && trim($val) !== '' ? trim($val) : null;
        } catch (Exception $e) {
            error_log('[SystemVersionBaselineRepairService] Panel baseline column notice: ' . $e->getMessage());
            return null;
        }
    }

    private function reconcileCoHostedReleasesFromPanel(
        PDO $pdo, string $projectRoot, string $prefix, string $profile,
    ): int {
        $manifest = self::readJsonFileSafe(rtrim($projectRoot, '/\\') . '/storage/updates/installed_manifest.json');
        $mTier = is_array($manifest) ? strtolower(trim((string) ($manifest['target_tier'] ?? ''))) : '';
        if ($mTier !== '' && $mTier !== 'all') {
            return 0;
        }
        $added = 0;
        try {
            $qTarget = SqlIdentifierValidator::quote($prefix . self::VER_TABLE_SUFFIX);
            $panelVerTable = AppTier::panel()->coreTable('system_version');
            $exStmt = $pdo->query(
                "SELECT `version` FROM {$qTarget} WHERE `status` = 'installed' AND `special_access` = 1"
            );
            $existing = $exStmt !== false
                ? array_fill_keys(array_map('strval', $exStmt->fetchAll(PDO::FETCH_COLUMN)), true)
                : [];
            $pStmt = $pdo->query(
                'SELECT `version`, `from_version`, `epoch`, `operation_type`, `package_filename`, '
                . '`package_size_bytes`, `package_checksum`, `signing_key_id`, `files_updated`, `files_deleted`, '
                . '`schema_changes`, `duration_ms`, `backup_reference`, `actor_id`, `applied_by`, '
                . "`execution_log_json`, `installed_at` FROM `{$panelVerTable}` WHERE `status` = 'installed' "
                . "AND `special_access` = 1 AND `operation_type` != 'initial_install' ORDER BY `installed_at` ASC"
            );
            $repo = new SqlSystemVersionRepository($pdo, $prefix);
            $tierSlugs = TierRegistry::names($projectRoot);
            foreach ($pStmt !== false ? $pStmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
                if ($this->shouldMirrorPanelReleaseRow($row, $existing, $tierSlugs)) {
                    $row['profile'] = $profile;
                    $row['status'] = self::STATUS_INSTALLED;
                    if ($repo->recordEntry($row) > 0) {
                        $existing[trim((string) $row['version'])] = true;
                        $added++;
                    }
                }
            }
        } catch (Exception $e) {
            error_log('[SystemVersionBaselineRepairService] Co-hosted release sync notice: ' . $e->getMessage());
        }

        return $added;
    }

    /**
     * @param array<string, bool> $existing
     * @param list<string>        $tierSlugs
     */
    private function shouldMirrorPanelReleaseRow(mixed $row, array $existing, array $tierSlugs): bool
    {
        $ver = is_array($row) ? trim((string) ($row['version'] ?? '')) : '';
        $pkg = is_array($row) ? strtolower((string) ($row['package_filename'] ?? '')) : '';
        $tierAlt = implode('|', array_map(static fn(string $s): string => preg_quote($s, '/'), $tierSlugs));

        return $ver !== '' && !isset($existing[$ver])
            && ($pkg === '' || $tierAlt === '' || preg_match('/^(?:' . $tierAlt . ')[-_]/', $pkg) !== 1);
    }

    private function normalizeTierProfileColumn(PDO $pdo, string $verTable, string $profile): int
    {
        try {
            $qTable = SqlIdentifierValidator::quote($verTable);
            $stmt = $pdo->prepare("UPDATE {$qTable} SET `profile` = :p WHERE `profile` != :p2");
            $stmt->execute([':p' => $profile, ':p2' => $profile]);

            return $stmt->rowCount();
        } catch (PDOException $e) {
            error_log('[SystemVersionBaselineRepairService] Profile normalize: ' . $e->getMessage());

            return 0;
        }
    }

    /** @return array<string, mixed>|null */
    private function fetchEarliestRow(PDO $pdo, string $verTable): ?array
    {
        try {
            $qTable = SqlIdentifierValidator::quote($verTable);
            $sql = "SELECT `version`, `from_version`, `installed_at` FROM {$qTable} "
                . 'WHERE `special_access` = 1 ORDER BY `installed_at` ASC, `id` ASC LIMIT 1';
            $stmt = $pdo->query($sql);
            $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log('[SystemVersionBaselineRepairService] Earliest row: ' . $e->getMessage());

            return null;
        }
    }

    /** @return array<string, bool> */
    private static function loadLowerTableSet(PDO $pdo): array
    {
        TierCatalogTableSyncHelper::resetMemoryState();
        $drv = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        return array_fill_keys(array_map('strtolower', array_keys(
            TierCatalogTableSyncHelper::loadTableColumnsMap($pdo, $drv)
        )), true);
    }

    /** @return array<string, mixed>|null */
    private static function readPhpConfigSafe(string $path): ?array
    {
        $loaded = (!is_link($path) && is_file($path) && is_readable($path))
            ? (static fn(string $p): mixed => include $p)($path) : null;
        return is_array($loaded) ? $loaded : null;
    }

    /** @return array<string, mixed>|null */
    private static function readJsonFileSafe(string $path): ?array
    {
        $raw = (!is_link($path) && is_file($path) && is_readable($path))
            ? AtomicFileWriter::invokeFilesystem(static fn(): string|false => file_get_contents($path))
            : false;
        $decoded = is_string($raw) && $raw !== '' && json_validate($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : null;
    }
}
