<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\PostInstall;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Installer\Contract\PostInstallHookInterface;
use App\Core\Installer\Service\TierCatalogTableSyncHelper;
use App\Core\Session\Application\Service\SessionLifetimePolicyResolver;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Automatically provisions initial role permissions, access levels, and profile fields for installed tier.
 */
final class ProfilePermissionsPostInstallHook implements PostInstallHookInterface
{
    private const string SQL_INSERT_REPLACE = 'INSERT OR REPLACE INTO';
    private const string SQL_INSERT = 'INSERT INTO';
    private const string DRIVER_SQLITE = 'sqlite';
    private const string TABLE_MODULES = 'core_module_records';
    private const string CMS_CUSTOMER_MODULES_SQL = "('cms_orders', 'cms_invoices', 'cms_cart', 'cms_checkout', "
        . "'cms_inquiries', 'cms_newsletter', 'cms_product_chats', 'cms_tickets', "
        . "'cms_returns', 'cms_complaints')";
    private const string CMS_CUSTOMER_EDITABLE_MODULES_SQL = "('cms_orders', 'cms_cart', 'cms_inquiries', "
        . "'cms_product_chats', 'cms_tickets', 'cms_returns', 'cms_complaints')";
    private const string SQL_SETTINGS_COLS = '(`category`, `setting_key`, `setting_value`, '
        . '`value_type`, `description`, `is_system`, `created_by`, `owner`) VALUES ';

    /**
     * {@inheritdoc}
     */
    public function execute(PDO $pdo, string $prefix, array $tierConfig, array $options): void
    {
        $safePrefix = SqlIdentifierValidator::assertIdentifier($prefix, 'table_prefix');
        $rawTierId = $tierConfig['id'] ?? 1;
        $tierId = is_numeric($rawTierId) && (int) $rawTierId > 0 ? (int) $rawTierId : 1;
        $tier = AppTier::tryFromTierId($tierId) ?? AppTier::from('panel');
        $rawName = is_string($tierConfig['name'] ?? null) ? strtolower(trim($tierConfig['name'])) : '';
        $profileName = $rawName !== '' ? $rawName : $tier->profileName();
        $label = is_string($tierConfig['label'] ?? null) ? $tierConfig['label'] : 'Ammonly';

        try {
            $this->provisionSettings($pdo, $safePrefix, $profileName, $label);
        } catch (PDOException $e) {
            error_log('ProfilePermissionsPostInstallHook settings notice: ' . $e->getMessage());
        }
        if (empty($options['_defer_physical_sync'])) {
            $this->provisionAccessLevels($pdo, $safePrefix, $tierId);
            $this->provisionProfileModules($pdo, $safePrefix, $tierId);
            $this->provisionProfileFields($pdo, $safePrefix, $tierId);
            $this->provisionProfileActions($pdo, $safePrefix, $tierId);
        }
        if (!empty($options['with_test'])) {
            $this->activateKeylessDemoIntegrations($pdo, $safePrefix);
        }
    }

    private function provisionSettings(PDO $pdo, string $prefix, string $profileName, string $tierLabel): void
    {
        $settingsTable = $this->resolveTable($pdo, $prefix, 'core_settings_records');
        if ($settingsTable === null) {
            return;
        }

        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === self::DRIVER_SQLITE;
        $verb = $isSqlite ? self::SQL_INSERT_REPLACE : self::SQL_INSERT;
        $dupClause = $isSqlite ? '' : ' ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)';

        $sql = "{$verb} {$settingsTable} " . self::SQL_SETTINGS_COLS .
            "('general', 'app_profile', :profile, 'string', 'Active tier profile', 1, 1, 1){$dupClause}";
        $stmt = $pdo->prepare($sql);
        if ($stmt !== false) {
            $stmt->execute([':profile' => $profileName]);
        }

        $tierKey = 'app_name_' . $profileName;
        $sqlTierName = "{$verb} {$settingsTable} " . self::SQL_SETTINGS_COLS .
            "('general', :tierKey, :label, 'string', 'Tier system name', 1, 1, 1){$dupClause}";
        $stmtTierName = $pdo->prepare($sqlTierName);
        if ($stmtTierName !== false) {
            $stmtTierName->execute([':tierKey' => $tierKey, ':label' => $tierLabel]);
        }

        $checkAppName = $pdo->query(
            "SELECT COUNT(*) FROM {$settingsTable} WHERE `setting_key` = 'app_name'"
        );
        $hasAppName = $checkAppName !== false && (int) $checkAppName->fetchColumn() > 0;
        if ($profileName === 'panel' || !$hasAppName) {
            $sqlName = "{$verb} {$settingsTable} " . self::SQL_SETTINGS_COLS .
                "('general', 'app_name', :label, 'string', 'Active tier system name', 1, 1, 1){$dupClause}";
            $stmtName = $pdo->prepare($sqlName);
            if ($stmtName !== false) {
                $stmtName->execute([':label' => $tierLabel]);
            }
        }
        $this->seedFallbackRuntimeSettingsIfAbsent($pdo, $settingsTable, $isSqlite, $profileName);
    }

    private function seedFallbackRuntimeSettingsIfAbsent(
        PDO $pdo, string $settingsTable, bool $isSqlite, string $profileName,
    ): void {
        $tier = AppTier::tryFromProfile($profileName);
        $isCms = $tier !== null
            ? (TierAccessPolicy::hasCapability($tier, 'cms') || $tier->descriptor()->exposesGuestPlane())
            : ($profileName === 'cms');
        $defaultTheme = $isCms ? 'cms_pro' : 'tabler';
        $ignoreVerb = $isSqlite ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
        $stmt = $pdo->prepare(
            "{$ignoreVerb} {$settingsTable} " . self::SQL_SETTINGS_COLS
            . '(:cat, :skey, :sval, :vtype, :descr, 1, 1, 1)'
        );
        if ($stmt === false) { return; }
        $defaultIdleTimeout = (string) ($isCms
            ? SessionLifetimePolicyResolver::DEFAULT_STOREFRONT_IDLE_TIMEOUT_SECONDS
            : SessionLifetimePolicyResolver::DEFAULT_IDLE_TIMEOUT_SECONDS);
        $defaults = [
            ['general', 'default_landing_route', '/dashboard', 'string', 'Default authenticated landing route'],
            ['appearance', 'default_theme_guest', $defaultTheme, 'string', 'Default guest shell theme'],
            ['appearance', 'default_theme_authenticated', $defaultTheme, 'string', 'Default authenticated shell theme'],
            ['general', 'timezone', 'UTC', 'string', 'Default tier timezone'],
            ['security', 'session_idle_timeout', $defaultIdleTimeout, 'integer', 'Session idle timeout in seconds'],
            ['security', 'session_warning_lead_seconds', '60', 'integer', 'Seconds before idle logout to warn user'],
            ['security', 'session_lifetime_seconds', '28800', 'integer', 'Authenticated session lifetime in seconds'],
            ['ui', 'datagrid_default_limit', '25', 'integer', 'Default DataGrid page size'],
            ['general', 'record_360_timeline_default_limit', '10', 'integer', 'Default 360 timeline page size'],
            ['general', 'record_360_relation_default_limit', '5', 'integer', 'Default 360 right-column tab page size'],
        ];
        foreach ($defaults as [$cat, $key, $val, $type, $desc]) {
            $stmt->execute([':cat' => $cat, ':skey' => $key, ':sval' => $val, ':vtype' => $type, ':descr' => $desc]);
        }
    }

    private function provisionAccessLevels(PDO $pdo, string $prefix, int $tierId = 1): void
    {
        $modulesTable = $this->resolveTable($pdo, $prefix, self::TABLE_MODULES);
        $accessTable = $this->resolveTable($pdo, $prefix, 'core_access_modules');
        if ($modulesTable === null || $accessTable === null) { return; }

        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === self::DRIVER_SQLITE;
        $verb = $isSqlite ? self::SQL_INSERT_REPLACE : self::SQL_INSERT;
        $dupClause = $isSqlite
            ? '' : ' ON DUPLICATE KEY UPDATE `access_level` = VALUES(`access_level`), `tier_id` = VALUES(`tier_id`)';
        $activePred = self::resolveActiveModulePredicate($pdo, $prefix . self::TABLE_MODULES);
        if (SqlTableSchemaHelper::hasColumn($pdo, $prefix . 'core_access_modules', 'access_id')) {
            $fullAccessId = self::resolveDictionaryIdByCode($pdo, $prefix . 'mod_access_records', 'admin_full') ?? 1;
            $sql = "{$verb} {$accessTable} (`access_id`, `module_id`, `module_name`, `tier_id`, `access_level`) "
                . "SELECT {$fullAccessId}, `id`, `name`, {$tierId}, 'public_read' FROM {$modulesTable} "
                . "WHERE {$activePred}{$dupClause}";
        } else {
            $sql = "{$verb} {$accessTable} (`module_id`, `module_name`, `tier_id`, `access_level`) "
                . "SELECT `id`, `name`, {$tierId}, 'public_read' FROM {$modulesTable} WHERE {$activePred}{$dupClause}";
        }
        $pdo->exec($sql);
    }

    private function provisionProfileModules(PDO $pdo, string $prefix, int $tierId = 1): void
    {
        $modulesTable = $this->resolveTable($pdo, $prefix, self::TABLE_MODULES);
        $profileModulesTable = $this->resolveTable($pdo, $prefix, 'core_profile_modules');
        if ($modulesTable === null || $profileModulesTable === null) { return; }

        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === self::DRIVER_SQLITE;
        $verb = $isSqlite ? self::SQL_INSERT_REPLACE : self::SQL_INSERT;
        $activePred = self::resolveActiveModulePredicate($pdo, $prefix . self::TABLE_MODULES);
        $dupTail = '`module_id` = VALUES(`module_id`), `tier_id` = VALUES(`tier_id`), '
            . '`module_name` = VALUES(`module_name`)';
        $dupAdmin = $isSqlite ? '' : ' ON DUPLICATE KEY UPDATE `can_view` = 1, `can_create` = 1, `can_edit` = 1, '
            . "`can_delete` = 1, {$dupTail}";
        $dupRead = $isSqlite ? '' : ' ON DUPLICATE KEY UPDATE `can_view` = 1, `can_create` = 0, `can_edit` = 0, '
            . "`can_delete` = 0, {$dupTail}";
        $cols = '(`profile_id`, `module_id`, `module_name`, `tier_id`, `can_view`, `can_create`, `can_edit`, '
            . '`can_delete`)';

        // Profile 1: Full Access (Administrator) & Profile 2: View Only (ReadOnly / CMS Guest)
        $pdo->exec("{$verb} {$profileModulesTable} {$cols} "
            . "SELECT 1, `id`, `name`, {$tierId}, 1, 1, 1, 1 FROM {$modulesTable} WHERE {$activePred}{$dupAdmin}");
        $pdo->exec("{$verb} {$profileModulesTable} {$cols} "
            . "SELECT 2, `id`, `name`, {$tierId}, 1, 0, 0, 0 FROM {$modulesTable} WHERE {$activePred}{$dupRead}");

        if ($prefix === AppTier::cms()->prefix() || $tierId === AppTier::cms()->tierId()) {
            $dupCust = $isSqlite ? '' : ' ON DUPLICATE KEY UPDATE `can_view` = 1, `can_create` = 1, '
                . '`can_edit` = VALUES(`can_edit`), `can_delete` = 0, `module_id` = VALUES(`module_id`), '
                . '`tier_id` = VALUES(`tier_id`)';
            $pdo->exec("{$verb} {$profileModulesTable} {$cols} SELECT 3, `id`, `name`, {$tierId}, 1, 1, "
                . 'CASE WHEN `name` IN ' . self::CMS_CUSTOMER_EDITABLE_MODULES_SQL . ' THEN 1 ELSE 0 END, 0 '
                . "FROM {$modulesTable} WHERE {$activePred} AND `name` IN " . self::CMS_CUSTOMER_MODULES_SQL
                . $dupCust);
        }
    }

    private function provisionProfileFields(PDO $pdo, string $prefix, int $tierId = 1): void
    {
        $modulesTable = $this->resolveTable($pdo, $prefix, self::TABLE_MODULES);
        $fieldsTable = $this->resolveTable($pdo, $prefix, 'core_field_records');
        $profileFieldsTable = $this->resolveTable($pdo, $prefix, 'core_profile_fields');
        if ($modulesTable === null || $fieldsTable === null || $profileFieldsTable === null) { return; }

        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === self::DRIVER_SQLITE;
        $verb = $isSqlite ? self::SQL_INSERT_REPLACE : self::SQL_INSERT;
        $dupEdit = $isSqlite ? '' : " ON DUPLICATE KEY UPDATE `permission` = 'edit', "
            . '`module_id` = VALUES(`module_id`), `tier_id` = VALUES(`tier_id`)';
        $dupView = $isSqlite ? '' : " ON DUPLICATE KEY UPDATE `permission` = 'view', "
            . '`module_id` = VALUES(`module_id`), `tier_id` = VALUES(`tier_id`)';
        $activePred = self::resolveActiveModulePredicate($pdo, $prefix . self::TABLE_MODULES, 'm');
        $cols = '(`profile_id`, `module_id`, `module_name`, `tier_id`, `field_key`, `permission`)';
        $from = "FROM {$fieldsTable} f JOIN {$modulesTable} m ON m.`id` = f.`module_id` WHERE {$activePred}";
        $pdo->exec("{$verb} {$profileFieldsTable} {$cols} SELECT 1, m.`id`, m.`name`, {$tierId}, f.`field_key`, "
            . "'edit' {$from}{$dupEdit}");
        $pdo->exec("{$verb} {$profileFieldsTable} {$cols} SELECT 2, m.`id`, m.`name`, {$tierId}, f.`field_key`, "
            . "'view' {$from}{$dupView}");
    }

    private function provisionProfileActions(PDO $pdo, string $prefix, int $tierId = 1): void
    {
        $actionsTable = $this->resolveTable($pdo, $prefix, 'core_profile_actions');
        if ($actionsTable === null) {
            return;
        }
        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === self::DRIVER_SQLITE;
        $ignoreVerb = $isSqlite ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
        foreach ([1, 2] as $profileId) {
            foreach (['api_documentation', 'ai_chat'] as $toolName) {
                $pdo->exec(
                    "{$ignoreVerb} {$actionsTable} "
                    . '(`profile_id`, `tier_id`, `module_name`, `action_name`, `is_permitted`) '
                    . "VALUES ({$profileId}, {$tierId}, '', '{$toolName}', 1)"
                );
            }
        }
        $pdo->exec(
            "{$ignoreVerb} {$actionsTable} (`profile_id`, `tier_id`, `module_name`, `action_name`, `is_permitted`) "
            . "VALUES (1, {$tierId}, '', 'add_widget', 1), (1, {$tierId}, 'workflows', 'manage', 1)"
            . ($tierId === 2 ? ", (1, 2, 'products', 'create_purchase_order', 1), "
                . "(1, 2, 'services', 'create_purchase_order', 1), (1, 2, 'digitals', 'create_purchase_order', 1), "
                . "(1, 2, 'cost_invoices', 'allocate_cost_invoice_orders', 1)" : '')
        );
    }

    private function activateKeylessDemoIntegrations(PDO $pdo, string $prefix): void
    {
        $table = $this->resolveTable($pdo, $prefix, 'mod_integrations_records');
        if ($table === null) {
            return;
        }

        $sql = "UPDATE {$table} SET `status` = 'active', `last_test_status` = 'success' "
            . "WHERE `setup_status` = 'configured' "
            . "AND (`api_key` IS NULL OR `api_key` = '') "
            . "AND `driver` NOT IN ('nbp_rates_a', 'ceneo_feed', 'google_merchant_feed', 'ai_commerce_feed') "
            . 'AND `special_access` = 1';
        $pdo->exec($sql);
    }

    private function resolveTable(PDO $pdo, string $prefix, string $suffix): ?string
    {
        $quotedTable = SqlIdentifierValidator::quote($prefix . $suffix);
        return $this->tableExists($pdo, $quotedTable) ? $quotedTable : null;
    }

    private function tableExists(PDO $pdo, string $quotedTable): bool
    {
        try {
        $stmt = $pdo->query("SELECT 1 FROM {$quotedTable} LIMIT 1");
            return $stmt !== false;
        } catch (PDOException $e) {
            error_log(sprintf('[ProfilePermissionsHook] Notice table %s: %s', $quotedTable, $e->getMessage()));
            return false;
        }
    }

    /** Backfills baseline module, field, and standard tool permissions across a tier's catalog tables. */
    public static function backfillCatalogPermissions(PDO $pdo, string $prefix, ?int $tierId = null): void
    {
        $modTable = $prefix . self::TABLE_MODULES;
        if (!TierCatalogTableSyncHelper::isBaseTable($pdo, $modTable)) { return; }
        [$tierExpr, $mTierExpr] = [$tierId !== null ? (string) $tierId : '`tier_id`', $tierId ?? 'm.`tier_id`'];
        $verb = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === self::DRIVER_SQLITE
            ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
        [$acc, $pMod, $fld, $pFld, $pAct] = [
            $prefix . 'core_access_modules', $prefix . 'core_profile_modules',
            $prefix . 'core_field_records', $prefix . 'core_profile_fields', $prefix . 'core_profile_actions',
        ];
        $activePred = self::resolveActiveModulePredicate($pdo, $modTable);
        if (TierCatalogTableSyncHelper::isBaseTable($pdo, $acc)) {
            $hasAid = SqlTableSchemaHelper::hasColumn($pdo, $acc, 'access_id');
            $fullAid = self::resolveDictionaryIdByCode($pdo, $prefix . 'mod_access_records', 'admin_full') ?? 1;
            $accSql = $hasAid
                ? "{$verb} `{$acc}` (`access_id`, `module_id`, `module_name`, `tier_id`, `access_level`) "
                    . "SELECT {$fullAid}, `id`, `name`, {$tierExpr}, 'public_read' FROM `{$modTable}` "
                    . "WHERE {$activePred}"
                : "{$verb} `{$acc}` (`module_id`, `module_name`, `tier_id`, `access_level`) "
                    . "SELECT `id`, `name`, {$tierExpr}, 'public_read' FROM `{$modTable}` WHERE {$activePred}";
            TierCatalogTableSyncHelper::execSafe($pdo, $accSql);
        }
        if (TierCatalogTableSyncHelper::isBaseTable($pdo, $pMod)) {
            $cols = '(`profile_id`, `module_id`, `module_name`, `tier_id`, '
                . '`can_view`, `can_create`, `can_edit`, `can_delete`)';
            $mFrom = "FROM `{$modTable}` WHERE {$activePred}";
            $batch = [
                "{$verb} `{$pMod}` {$cols} SELECT 1, `id`, `name`, {$tierExpr}, 1, 1, 1, 1 {$mFrom}",
                "{$verb} `{$pMod}` {$cols} SELECT 2, `id`, `name`, {$tierExpr}, 1, 0, 0, 0 {$mFrom}",
            ];
            if (self::isCmsCatalogTarget($prefix, $tierId)) {
                $editExpr = 'CASE WHEN `name` IN ' . self::CMS_CUSTOMER_EDITABLE_MODULES_SQL . ' THEN 1 ELSE 0 END';
                $batch[] = "{$verb} `{$pMod}` {$cols} SELECT 3, `id`, `name`, {$tierExpr}, 1, 1, {$editExpr}, 0 "
                    . "{$mFrom} AND `name` IN " . self::CMS_CUSTOMER_MODULES_SQL;
            }
            TierCatalogTableSyncHelper::execBatch($pdo, $batch);
        }
        if (TierCatalogTableSyncHelper::isBaseTable($pdo, $fld)
            && TierCatalogTableSyncHelper::isBaseTable($pdo, $pFld)
        ) {
            $mActivePred = self::resolveActiveModulePredicate($pdo, $modTable, 'm');
            $fCols = '(`profile_id`, `module_id`, `module_name`, `tier_id`, `field_key`, `permission`)';
            $from = "FROM `{$fld}` f INNER JOIN `{$modTable}` m ON m.`id` = f.`module_id` WHERE {$mActivePred}";
            TierCatalogTableSyncHelper::execBatch($pdo, [
                "{$verb} `{$pFld}` {$fCols} SELECT 1, m.`id`, m.`name`, {$mTierExpr}, f.`field_key`, 'edit' {$from}",
                "{$verb} `{$pFld}` {$fCols} SELECT 2, m.`id`, m.`name`, {$mTierExpr}, f.`field_key`, 'view' {$from}",
            ]);
        }
        self::backfillProfileActions($pdo, $pAct, $verb, $tierId ?? 1);
    }

    private static function resolveActiveModulePredicate(PDO $pdo, string $rawModulesTable, string $alias = ''): string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $rawModulesTable);
        $col = (!isset($cols['special_access']) && isset($cols['is_active'])) ? 'is_active' : 'special_access';
        $pfx = $alias !== '' ? $alias . '.' : '';

        return "{$pfx}`{$col}` = 1";
    }

    private static function isCmsCatalogTarget(string $prefix, ?int $tierId): bool
    {
        $t = ($tierId !== null ? AppTier::tryFromTierId($tierId) : null) ?? AppTier::tryFromPrefix($prefix);
        return $t !== null && ($t->hasCapability('cms') || $t->descriptor()->exposesGuestPlane());
    }

    private static function backfillProfileActions(PDO $pdo, string $pAct, string $verb, int $tid): void
    {
        if (!TierCatalogTableSyncHelper::isBaseTable($pdo, $pAct)) { return; }
        $actCols = TierCatalogTableSyncHelper::resolveColumnList($pdo, $pAct);
        $wsExtra = $tid === 2 ? ", (1, 2, 'products', 'create_purchase_order', 1), "
            . "(1, 2, 'services', 'create_purchase_order', 1), (1, 2, 'digitals', 'create_purchase_order', 1), "
            . "(1, 2, 'cost_invoices', 'allocate_cost_invoice_orders', 1)" : '';
        $sql = str_contains($actCols, '`tier_id`')
            ? "{$verb} `{$pAct}` (`profile_id`, `tier_id`, `module_name`, `action_name`, `is_permitted`) VALUES "
                . "(1, {$tid}, '', 'api_documentation', 1), (1, {$tid}, '', 'ai_chat', 1), "
                . "(1, {$tid}, '', 'add_widget', 1), (1, {$tid}, 'workflows', 'manage', 1), "
                . "(2, {$tid}, '', 'api_documentation', 1), (2, {$tid}, '', 'ai_chat', 1)" . $wsExtra
            : "{$verb} `{$pAct}` (`profile_id`, `action_name`, `is_permitted`) VALUES "
                . "(1, 'api_documentation', 1), (1, 'ai_chat', 1), (1, 'add_widget', 1), "
                . "(2, 'api_documentation', 1), (2, 'ai_chat', 1)";
        TierCatalogTableSyncHelper::execSafe($pdo, $sql);
    }

    private static function resolveDictionaryIdByCode(PDO $pdo, string $tableName, string $code): ?int
    {
        if (!TierCatalogTableSyncHelper::isBaseTable($pdo, $tableName)) { return null; }
        $resolved = null;
        try {
            $quoted = SqlIdentifierValidator::quote($tableName);
            $stmt = $pdo->prepare(
                "SELECT `id` FROM {$quoted} WHERE `code` = :code AND `special_access` = 1 ORDER BY `id` ASC LIMIT 1"
            );
            if ($stmt !== false && $stmt->execute([':code' => $code])) {
                $id = $stmt->fetchColumn();
                $stmt->closeCursor();
                $resolved = ($id !== false && (int) $id > 0) ? (int) $id : null;
            }
        } catch (PDOException $e) {
            error_log($e->getMessage());
        }

        return $resolved;
    }
}
