<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\PostInstall;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Installer\Contract\PostInstallHookInterface;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Automatically provisions initial role permissions, access levels, and profile fields for installed tier.
 *
 * Replaces monolithic 99_profile.sql scripts with unified, idempotent PostInstall provisioning.
 *
 * @package App\Core\Installer\PostInstall
 */
final class ProfilePermissionsPostInstallHook implements PostInstallHookInterface
{
    private const string SQL_INSERT_REPLACE = 'INSERT OR REPLACE INTO';
    private const string SQL_INSERT = 'INSERT INTO';
    private const string DRIVER_SQLITE = 'sqlite';
    private const string TABLE_MODULES = 'core_module_records';
    private const string SQL_SETTINGS_COLS = '(`category`, `setting_key`, `setting_value`, '
        . '`value_type`, `description`, `is_system`, `created_by`, `owner`) VALUES ';

    /**
     * {@inheritdoc}
     */
    public function execute(PDO $pdo, string $prefix, array $tierConfig, array $options): void
    {
        $safePrefix = SqlIdentifierValidator::assertIdentifier($prefix, 'table_prefix');
        $rawTierId = $tierConfig['id'] ?? 1;
        $tier = AppTier::tryFromTierId(is_numeric($rawTierId) ? (int) $rawTierId : 1) ?? AppTier::from('panel');
        $tierId = $tier->tierId();
        $profileName = $tier->profileName();
        $label = is_string($tierConfig['label'] ?? null) ? $tierConfig['label'] : 'Ammonly';

        $this->provisionSettings($pdo, $safePrefix, $profileName, $label);
        if (empty($options['_defer_physical_sync'])) {
            $this->provisionAccessLevels($pdo, $safePrefix, $tierId);
            $this->provisionProfileModules($pdo, $safePrefix, $tierId);
            $this->provisionProfileFields($pdo, $safePrefix, $tierId);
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
    }

    private function provisionAccessLevels(PDO $pdo, string $prefix, int $tierId = 1): void
    {
        $modulesTable = $this->resolveTable($pdo, $prefix, self::TABLE_MODULES);
        $accessTable = $this->resolveTable($pdo, $prefix, 'core_access_modules');
        if ($modulesTable === null || $accessTable === null) {
            return;
        }

        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === self::DRIVER_SQLITE;
        $verb = $isSqlite ? self::SQL_INSERT_REPLACE : self::SQL_INSERT;
        $dupClause = $isSqlite
            ? ''
            : ' ON DUPLICATE KEY UPDATE `access_level` = VALUES(`access_level`), `tier_id` = VALUES(`tier_id`)';

        $sql = "{$verb} {$accessTable} (`module_id`, `module_name`, `tier_id`, `access_level`) " .
            "SELECT `id`, `name`, {$tierId}, 'public_read' FROM {$modulesTable} " .
            "WHERE `is_active` = 1{$dupClause}";
        $pdo->exec($sql);
    }

    private function provisionProfileModules(PDO $pdo, string $prefix, int $tierId = 1): void
    {
        $modulesTable = $this->resolveTable($pdo, $prefix, self::TABLE_MODULES);
        $profileModulesTable = $this->resolveTable($pdo, $prefix, 'core_profile_modules');
        if ($modulesTable === null || $profileModulesTable === null) {
            return;
        }

        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === self::DRIVER_SQLITE;
        $verb = $isSqlite ? self::SQL_INSERT_REPLACE : self::SQL_INSERT;
        $dupAdmin = $isSqlite
            ? ''
            : ' ON DUPLICATE KEY UPDATE `can_view` = 1, `can_create` = 1, `can_edit` = 1, `can_delete` = 1, ' .
              '`module_id` = VALUES(`module_id`), `tier_id` = VALUES(`tier_id`), `module_name` = VALUES(`module_name`)';
        $dupRead = $isSqlite
            ? ''
            : ' ON DUPLICATE KEY UPDATE `can_view` = 1, `can_create` = 0, `can_edit` = 0, `can_delete` = 0, ' .
              '`module_id` = VALUES(`module_id`), `tier_id` = VALUES(`tier_id`), `module_name` = VALUES(`module_name`)';

        // Profile 1: Full Access (Administrator)
        $adminSql = "{$verb} {$profileModulesTable} " .
            '(`profile_id`, `module_id`, `module_name`, `tier_id`, `can_view`, `can_create`, ' .
            '`can_edit`, `can_delete`) ' .
            "SELECT 1, `id`, `name`, {$tierId}, 1, 1, 1, 1 FROM {$modulesTable} WHERE `is_active` = 1{$dupAdmin}";
        $pdo->exec($adminSql);

        // Profile 2: View Only (ReadOnly)
        $readSql = "{$verb} {$profileModulesTable} " .
            '(`profile_id`, `module_id`, `module_name`, `tier_id`, `can_view`, `can_create`, ' .
            '`can_edit`, `can_delete`) ' .
            "SELECT 2, `id`, `name`, {$tierId}, 1, 0, 0, 0 FROM {$modulesTable} WHERE `is_active` = 1{$dupRead}";
        $pdo->exec($readSql);
    }

    private function provisionProfileFields(PDO $pdo, string $prefix, int $tierId = 1): void
    {
        $modulesTable = $this->resolveTable($pdo, $prefix, self::TABLE_MODULES);
        $fieldsTable = $this->resolveTable($pdo, $prefix, 'core_field_records');
        $profileFieldsTable = $this->resolveTable($pdo, $prefix, 'core_profile_fields');
        if ($modulesTable === null || $fieldsTable === null || $profileFieldsTable === null) {
            return;
        }

        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === self::DRIVER_SQLITE;
        $verb = $isSqlite ? self::SQL_INSERT_REPLACE : self::SQL_INSERT;
        $dupEdit = $isSqlite
            ? ''
            : ' ON DUPLICATE KEY UPDATE `permission` = \'edit\', ' .
              '`module_id` = VALUES(`module_id`), `tier_id` = VALUES(`tier_id`)';
        $dupView = $isSqlite
            ? ''
            : ' ON DUPLICATE KEY UPDATE `permission` = \'view\', ' .
              '`module_id` = VALUES(`module_id`), `tier_id` = VALUES(`tier_id`)';

        // Profile 1: Edit permissions on all active fields
        $adminFieldsSql = "{$verb} {$profileFieldsTable} " .
            '(`profile_id`, `module_id`, `module_name`, `tier_id`, `field_key`, `permission`) ' .
            "SELECT 1, m.`id`, m.`name`, {$tierId}, f.`field_key`, 'edit' " .
            "FROM {$fieldsTable} f JOIN {$modulesTable} m ON m.`id` = f.`module_id` " .
            "WHERE m.`is_active` = 1{$dupEdit}";
        $pdo->exec($adminFieldsSql);

        // Profile 2: View permissions on all active fields
        $readFieldsSql = "{$verb} {$profileFieldsTable} " .
            '(`profile_id`, `module_id`, `module_name`, `tier_id`, `field_key`, `permission`) ' .
            "SELECT 2, m.`id`, m.`name`, {$tierId}, f.`field_key`, 'view' " .
            "FROM {$fieldsTable} f JOIN {$modulesTable} m ON m.`id` = f.`module_id` " .
            "WHERE m.`is_active` = 1{$dupView}";
        $pdo->exec($readFieldsSql);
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
}
