<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleTierInspector;
use App\Core\Module\Domain\Contract\CrudModuleManifestInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;

/**
 * Service responsible for automatically registering modules, menus, and prefixes in system database.
 */
readonly class ModuleRegistrar
{
    private const string SQL_INSERT_REPLACE = 'INSERT OR REPLACE INTO';
    private const string SQL_INSERT = 'INSERT INTO';
    private const string SQL_ON_DUP = ' ON DUPLICATE KEY UPDATE ';

    private string $tablePrefix;
    private ModuleMenuRegistrar $menuRegistrar;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolved, 'table_prefix');
        $this->menuRegistrar = new ModuleMenuRegistrar($this->pdo, $this->tablePrefix);
    }

    /** Registers or updates a CRUD module and its associated navigation and prefix sequences. */
    public function registerModule(CrudModuleManifestInterface $manifest, int $userId = 1): int
    {
        $moduleId = $this->upsertModuleRecord($manifest, $userId);
        if (!empty($manifest->getMenu())) {
            $this->upsertMenuRecord($manifest, $userId);
        }
        if (!empty($manifest->getPrefix())) {
            $this->upsertPrefixRecord($moduleId, $manifest->getPrefix(), $userId);
        }
        if (!empty($manifest->getSettings())) {
            $this->upsertSettings($manifest->getSettings(), $userId);
        }
        if (!empty($manifest->getActions())) {
            $this->upsertActions($moduleId, $manifest->getActions(), $userId);
        }
        if (!empty($manifest->getParameterSchema())) {
            $this->upsertParameterSchema($moduleId, $manifest->getParameterSchema(), $userId);
        }

        return $moduleId;
    }

    /** Upserts record into core_module_records. */
    public function upsertModuleRecord(CrudModuleManifestInterface $manifest, int $userId = 1): int
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');
        $apiEndpoint = $manifest->getApiEndpoint() ?? ('/api/v1/engine/' . $manifest->getName() . '/list');
        $resolvedTier = AppTier::tryFromProfile($manifest->getTier()) ?? AppTier::from('panel');
        $tier = $resolvedTier->profileName();
        $tierId = $resolvedTier->tierId();

        $isSqlite = $this->isSqlite();
        $verb = $this->resolveInsertVerb();
        $updateClause = $isSqlite ? '' : self::SQL_ON_DUP
            . '`type` = VALUES(`type`), `label` = VALUES(`label`), `route_url` = VALUES(`route_url`), '
            . '`api_endpoint` = VALUES(`api_endpoint`), `icon_class` = VALUES(`icon_class`), '
            . '`version` = VALUES(`version`), `has_list` = VALUES(`has_list`), `has_grid` = VALUES(`has_grid`), '
            . '`has_calendar` = VALUES(`has_calendar`), `has_kanban` = VALUES(`has_kanban`), '
            . '`has_tree` = VALUES(`has_tree`), `default_view` = VALUES(`default_view`), '
            . '`description` = VALUES(`description`), `table_name` = VALUES(`table_name`), '
            . '`table_alias` = VALUES(`table_alias`), `tier_id` = VALUES(`tier_id`), `tier` = VALUES(`tier`)';

        $sql = "{$verb} {$table} ("
            . '`id`, `type`, `name`, `label`, `route_url`, `api_endpoint`, `icon_class`, '
            . '`version`, `is_active`, `has_list`, `has_grid`, `has_calendar`, `has_kanban`, `has_tree`, '
            . '`default_view`, `description`, `table_name`, `table_alias`, `tier_id`, `tier`, '
            . '`created_by`, `owner`) VALUES ('
            . ':id, :type, :name, :label, :route_url, :api_endpoint, :icon_class, '
            . ':version, 1, :has_list, :has_grid, :has_calendar, :has_kanban, :has_tree, '
            . ':default_view, :description, :table_name, :table_alias, :tier_id, :tier, '
            . ":created_by, :owner){$updateClause}";

        $moduleType = match (strtolower(trim($manifest->getType()))) {
            'crud' => 'crud',
            'dynamic', 'checkout', 'catalog' => 'dynamic',
            'log' => 'log',
            default => 'crud',
        };

        $rawTable = $manifest->getTableName();
        $allPfx = array_values(array_unique(['a_', 'u_', 't_', ...TierRegistry::prefixes()]));
        $pfxGroup = implode('|', array_map(static fn(string $p): string => preg_quote($p, '/'), $allPfx));
        $prefixPattern = $resolvedTier->isControlPlane() ? '/^(?:a_|u_)/' : '/^(?:' . $pfxGroup . ')/';
        $resolvedTable = $rawTable === null
            ? null
            : (string) preg_replace($prefixPattern, $resolvedTier->prefix(), $rawTable);
        if ($resolvedTable !== null && $resolvedTable !== '') {
            $resolvedTable = SqlIdentifierValidator::assertIdentifier($resolvedTable, 'table_name');
        }

        $resolvedId = $this->resolveCollisionFreeId($manifest, $table);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':id' => $resolvedId,
            ':type' => $moduleType,
            ':name' => $manifest->getName(),
            ':label' => $manifest->getLabel(),
            ':route_url' => $manifest->getRouteUrl(),
            ':api_endpoint' => $apiEndpoint,
            ':icon_class' => $manifest->getIconClass(),
            ':version' => $manifest->getVersion(),
            ':has_list' => $manifest->hasList() ? 1 : 0,
            ':has_grid' => $manifest->hasGrid() ? 1 : 0,
            ':has_calendar' => $manifest->hasCalendar() ? 1 : 0,
            ':has_kanban' => $manifest->hasKanban() ? 1 : 0,
            ':has_tree' => $manifest->hasTree() ? 1 : 0,
            ':default_view' => $manifest->getDefaultView(),
            ':description' => $manifest->getDescription(),
            ':table_name' => $resolvedTable,
            ':table_alias' => $manifest->getTableAlias(),
            ':tier_id' => $tierId,
            ':tier' => $tier,
            ':created_by' => $userId,
            ':owner' => $userId,
        ]);

        $queryStmt = $this->pdo->prepare(
            "SELECT `id` FROM {$table} WHERE `name` = :name AND `tier_id` = :tier_id LIMIT 1"
        );
        $queryStmt->execute([':name' => $manifest->getName(), ':tier_id' => $tierId]);
        $moduleId = (int) $queryStmt->fetchColumn();
        if ($manifest->isConfiguration()) {
            SqlModuleTierInspector::persistConfigurationFlagIfSupported(
                $this->pdo,
                $table,
                $manifest->getName(),
                $tierId
            );
        }
        if ($manifest->getAssets() !== []) {
            SqlModuleTierInspector::persistAssetsJsonIfSupported(
                $this->pdo,
                $table,
                $manifest->getName(),
                $tierId,
                $manifest->getAssets()
            );
        }

        return $moduleId;
    }

    /** Auto-provisions parent menu group if needed and registers module menu item. */
    public function upsertMenuRecord(CrudModuleManifestInterface $manifest, int $userId = 1): void
    {
        $this->menuRegistrar->upsertMenuRecord($manifest, $userId);
    }

    /** @param array<string, mixed> $prefixConfig */
    public function upsertPrefixRecord(int $moduleId, array $prefixConfig, int $userId = 1): void
    {
        $fieldTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_field_records');
        $prefixTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_prefix_records');
        $fieldKey = (string) ($prefixConfig['field_key'] ?? '');

        $fieldId = null;
        if ($fieldKey !== '') {
            $fStmt = $this->pdo->prepare(
                "SELECT `id` FROM {$fieldTable} WHERE `module_id` = :mid AND `field_key` = :fkey LIMIT 1"
            );
            $fStmt->execute([':mid' => $moduleId, ':fkey' => $fieldKey]);
            $fieldId = $fStmt->fetchColumn();
        }
        if ($fieldId === false || $fieldId === null) {
            $autoStmt = $this->pdo->prepare(
                "SELECT `id` FROM {$fieldTable} WHERE `module_id` = :mid AND `field_key` LIKE '%_no' LIMIT 1"
            );
            $autoStmt->execute([':mid' => $moduleId]);
            $fieldId = $autoStmt->fetchColumn();
        }
        if ($fieldId === false || $fieldId === null) {
            return;
        }

        $isSqlite = $this->isSqlite();
        $verb = $this->resolveInsertVerb();
        $updateClause = $isSqlite ? '' : self::SQL_ON_DUP
            . '`prefix` = VALUES(`prefix`), `pattern` = VALUES(`pattern`), `leading_zeros` = VALUES(`leading_zeros`)';

        $sql = "{$verb} {$prefixTable} ("
            . '`module_id`, `field_id`, `name`, `prefix`, `pattern`, `leading_zeros`, '
            . '`start_number`, `current_number`, `reset_frequency`, `is_active`, `created_by`, `owner`) VALUES ('
            . ":mid, :fid, :name, :code, :pattern, :zeros, 1, :curr, 'never', 1, :uid1, :uid2){$updateClause}";

        $this->pdo->prepare($sql)->execute([
            ':mid' => $moduleId,
            ':fid' => (int) $fieldId,
            ':name' => (string) ($prefixConfig['name'] ?? 'Sequence Number'),
            ':code' => (string) ($prefixConfig['code'] ?? ''),
            ':pattern' => (string) ($prefixConfig['pattern'] ?? '{PREFIX}-{NUMBER}'),
            ':zeros' => (int) ($prefixConfig['leading_zeros'] ?? 4),
            ':curr' => (int) ($prefixConfig['current_number'] ?? 1),
            ':uid1' => $userId,
            ':uid2' => $userId,
        ]);
    }

    /** @param array<string, mixed> $settings */
    public function upsertSettings(array $settings, int $userId = 1): void
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_settings_records');
        $verb = $this->resolveInsertVerb();
        $updateClause = $this->isSqlite() ? '' : self::SQL_ON_DUP . '`setting_value` = VALUES(`setting_value`)';

        $sql = "{$verb} {$table} ("
            . '`setting_key`, `setting_value`, `description`, `category`, `used_by`, `created_by`, `owner`) VALUES ('
            . ":key, :val, :desc, :cat, 'ModuleRegistrar', :uid1, :uid2){$updateClause}";

        $stmt = $this->pdo->prepare($sql);
        foreach ($settings as $key => $conf) {
            $val = is_array($conf) ? (string) ($conf['value'] ?? '') : (string) $conf;
            $desc = is_array($conf) ? (string) ($conf['description'] ?? "Module setting {$key}") : "Setting {$key}";
            $cat = is_array($conf) ? (string) ($conf['category'] ?? 'module') : 'module';

            $stmt->execute([
                ':key' => (string) $key, ':val' => $val, ':desc' => $desc,
                ':cat' => $cat, ':uid1' => $userId, ':uid2' => $userId,
            ]);
        }
    }

    /** @param list<array<string, mixed>> $actions */
    public function upsertActions(int $moduleId, array $actions, int $userId = 1): void
    {
        if (empty($actions)) {
            return;
        }

        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_action_records');
        $verb = $this->resolveInsertVerb();
        $updateClause = $this->isSqlite() ? '' : self::SQL_ON_DUP
            . '`label` = VALUES(`label`), `target_type` = VALUES(`target_type`), '
            . '`handler_key` = VALUES(`handler_key`), `icon_class` = VALUES(`icon_class`), '
            . '`button_class` = VALUES(`button_class`), `confirmation_required` = VALUES(`confirmation_required`), '
            . '`confirmation_message` = VALUES(`confirmation_message`), `sort_order` = VALUES(`sort_order`)';

        $sql = "{$verb} {$table} ("
            . '`module_id`, `name`, `label`, `category`, `target_type`, `handler_key`, '
            . '`icon_class`, `button_class`, `confirmation_required`, `confirmation_message`, '
            . '`sort_order`, `is_active`, `is_system`, `created_by`, `owner`) VALUES ('
            . ':mid, :name, :label, :cat, :ttype, :hkey, :icon, :btn, :conf_req, :conf_msg, '
            . ":sort, 1, 0, :uid1, :uid2){$updateClause}";

        $stmt = $this->pdo->prepare($sql);
        foreach ($actions as $act) {
            $stmt->execute([
                ':mid' => $moduleId,
                ':name' => (string) ($act['name'] ?? ''),
                ':label' => (string) ($act['label'] ?? ''),
                ':cat' => (string) ($act['category'] ?? 'grid_bulk'),
                ':ttype' => (string) ($act['target_type'] ?? 'bulk'),
                ':hkey' => (string) ($act['handler_key'] ?? ''),
                ':icon' => (string) ($act['icon_class'] ?? ''),
                ':btn' => (string) ($act['button_class'] ?? 'btn-outline-secondary'),
                ':conf_req' => !empty($act['confirmation_required']) ? 1 : 0,
                ':conf_msg' => isset($act['confirmation_message']) ? (string) $act['confirmation_message'] : null,
                ':sort' => (int) ($act['sort_order'] ?? 10),
                ':uid1' => $userId,
                ':uid2' => $userId,
            ]);
        }
    }

    /** @param array<string, array<string, mixed>> $parameterSchema */
    public function upsertParameterSchema(int $moduleId, array $parameterSchema, int $userId = 1): void
    {
        if (empty($parameterSchema)) {
            return;
        }

        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_settings_records');
        $verb = $this->resolveInsertVerb();
        $updateClause = $this->isSqlite() ? '' : self::SQL_ON_DUP . '`setting_value` = VALUES(`setting_value`)';

        $sql = "{$verb} {$table} ("
            . '`setting_key`, `setting_value`, `description`, `category`, `used_by`, `created_by`, `owner`) VALUES ('
            . ":key, :val, :desc, 'module_param', 'ModuleRegistrar', :uid1, :uid2){$updateClause}";

        $stmt = $this->pdo->prepare($sql);
        foreach ($parameterSchema as $paramKey => $config) {
            $val = is_array($config) ? (string) json_encode($config, JSON_UNESCAPED_SLASHES) : (string) $config;
            $stmt->execute([
                ':key' => sprintf('module.%d.param.%s', $moduleId, (string) $paramKey),
                ':val' => $val,
                ':desc' => sprintf('Module #%d parameter schema for %s', $moduleId, (string) $paramKey),
                ':uid1' => $userId,
                ':uid2' => $userId,
            ]);
        }
    }

    private function resolveCollisionFreeId(CrudModuleManifestInterface $manifest, string $quotedTable): ?int
    {
        $panelPrefix = AppTier::panel()->prefix();
        if (
            $manifest->getId() !== null
            || $this->tablePrefix === AppTier::panel()->prefix()
            || $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
        ) {
            return $manifest->getId();
        }
        $resolved = null;
        try {
            $existing = $this->pdo->prepare("SELECT `id` FROM {$quotedTable} WHERE `name` = :name LIMIT 1");
            $existing->execute([':name' => $manifest->getName()]);
            $found = $existing->fetchColumn();
            if ($found !== false && (int) $found > 0) {
                $resolved = (int) $found;
            } else {
                $nextStmt = $this->pdo->query(
                    "SELECT GREATEST(COALESCE((SELECT MAX(`id`) FROM {$quotedTable}), 0), "
                    . "COALESCE((SELECT MAX(`id`) FROM `{$panelPrefix}core_module_records`), 0), 1199) + 1"
                );
                $resolved = $nextStmt !== false ? (int) $nextStmt->fetchColumn() : null;
            }
        } catch (PDOException $e) {
            error_log('[ModuleRegistrar] ID collision guard skipped: ' . $e->getMessage());
        }

        return $resolved;
    }

    private function isSqlite(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    private function resolveInsertVerb(): string
    {
        return $this->isSqlite() ? self::SQL_INSERT_REPLACE : self::SQL_INSERT;
    }
}

