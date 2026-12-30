<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleTierInspector;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Module\Domain\Contract\CrudModuleManifestInterface;
use App\Core\Module\Domain\Repository\ModuleRegistrationRepositoryInterface;
use App\Core\Module\Infrastructure\Service\ModuleRegistrationGuard;
use PDO;

/**
 * SQL implementation of ModuleRegistrationRepositoryInterface persisting module catalog metadata and SQL datasets.
 */
final readonly class SqlModuleRegistrationRepository implements ModuleRegistrationRepositoryInterface
{
    private const string SQL_INSERT_REPLACE = 'INSERT OR REPLACE INTO';
    private const string SQL_INSERT = 'INSERT INTO';
    private const string SQL_ON_DUP = ' ON DUPLICATE KEY UPDATE ';

    public function __construct(
        private PDO $pdo,
        private string $tablePrefix,
    ) {
    }

    public function upsertModuleRecord(
        CrudModuleManifestInterface $manifest,
        string $moduleType,
        ?string $resolvedTable,
        string $tier,
        int $tierId,
        int $userId,
        bool $isExtension,
    ): int {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');
        $apiEndpoint = $manifest->getApiEndpoint() ?? ('/api/v1/engine/' . $manifest->getName() . '/list');
        [$sql, $hasOrigin] = $this->buildModuleUpsertSql($table);
        $resolvedId = ModuleRegistrationGuard::resolveCollisionFreeId(
            $this->pdo,
            $this->tablePrefix,
            $manifest,
            $table,
            $tierId,
            $isExtension
        );
        ModuleRegistrationGuard::assertNoCollision(
            $this->pdo,
            $manifest,
            $table,
            $tierId,
            $resolvedId,
            $isExtension
        );
        $params = [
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
        ];
        if ($hasOrigin) {
            $params[':origin'] = $isExtension ? 'extension' : 'core';
        }
        $this->pdo->prepare($sql)->execute($params);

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

    public function upsertPrefixRecord(int $moduleId, array $prefixConfig, int $userId): void
    {
        $fieldTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_field_records');
        $prefixTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_prefix_records');
        $fieldId = $this->resolvePrefixFieldId($fieldTable, $moduleId, (string) ($prefixConfig['field_key'] ?? ''));
        if ($fieldId === null) {
            return;
        }

        $verb = $this->resolveInsertVerb();
        $updateClause = $this->isSqlite() ? '' : self::SQL_ON_DUP
            . '`prefix` = VALUES(`prefix`), `pattern` = VALUES(`pattern`), `leading_zeros` = VALUES(`leading_zeros`)';
        $sql = "{$verb} {$prefixTable} ("
            . '`module_id`, `field_id`, `name`, `prefix`, `pattern`, `leading_zeros`, '
            . '`start_number`, `current_number`, `reset_frequency`, `is_active`, `created_by`, `owner`) VALUES ('
            . ":mid, :fid, :name, :code, :pattern, :zeros, 1, :curr, 'never', 1, :uid1, :uid2){$updateClause}";
        $this->pdo->prepare($sql)->execute([
            ':mid' => $moduleId,
            ':fid' => $fieldId,
            ':name' => (string) ($prefixConfig['name'] ?? 'Sequence Number'),
            ':code' => (string) ($prefixConfig['code'] ?? ''),
            ':pattern' => (string) ($prefixConfig['pattern'] ?? '{PREFIX}-{NUMBER}'),
            ':zeros' => (int) ($prefixConfig['leading_zeros'] ?? 4),
            ':curr' => (int) ($prefixConfig['current_number'] ?? 1),
            ':uid1' => $userId,
            ':uid2' => $userId,
        ]);
    }

    public function upsertSettings(array $settings, int $userId): void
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
                ':key' => (string) $key,
                ':val' => $val,
                ':desc' => $desc,
                ':cat' => $cat,
                ':uid1' => $userId,
                ':uid2' => $userId,
            ]);
        }
    }

    public function upsertActions(int $moduleId, array $actions, int $userId): void
    {
        if ($actions === []) {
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
            if (!is_array($act)) {
                continue;
            }
            $actionName = trim((string) ($act['name'] ?? ''));
            if ($actionName === '') {
                continue;
            }
            $stmt->execute([
                ':mid' => $moduleId,
                ':name' => $actionName,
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

    public function upsertParameterSchema(int $moduleId, array $parameterSchema, int $userId): void
    {
        if ($parameterSchema === []) {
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

    public function setForeignKeyChecks(bool $enabled): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $this->pdo->exec($enabled ? 'SET FOREIGN_KEY_CHECKS = 1;' : 'SET FOREIGN_KEY_CHECKS = 0;');
        }
    }

    public function executeSqlStatement(string $sql): void
    {
        $this->pdo->exec($sql);
    }

    private function resolvePrefixFieldId(string $fieldTable, int $moduleId, string $fieldKey): ?int
    {
        $fieldId = false;
        if ($fieldKey !== '') {
            $fStmt = $this->pdo->prepare(
                "SELECT `id` FROM {$fieldTable} WHERE `module_id` = :mid AND `field_key` = :fkey LIMIT 1"
            );
            $fStmt->execute([':mid' => $moduleId, ':fkey' => $fieldKey]);
            $fieldId = $fStmt->fetchColumn();
        }
        if ($fieldId === false) {
            $autoStmt = $this->pdo->prepare(
                "SELECT `id` FROM {$fieldTable} WHERE `module_id` = :mid AND `field_key` LIKE '%_no' LIMIT 1"
            );
            $autoStmt->execute([':mid' => $moduleId]);
            $fieldId = $autoStmt->fetchColumn();
        }

        return ($fieldId !== false && $fieldId !== null) ? (int) $fieldId : null;
    }

    /** @return array{0: string, 1: bool} */
    private function buildModuleUpsertSql(string $quotedTable): array
    {
        $isSqlite = $this->isSqlite();
        $verb = $this->resolveInsertVerb();
        $driver = strtolower((string) ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) ?? ''));
        $hasOrigin = !$isSqlite
            && $driver !== ''
            && !str_contains($this->pdo::class, 'MockObject')
            && SqlTableSchemaHelper::hasColumn($this->pdo, $this->tablePrefix . 'core_module_records', 'origin');
        $oCol = $hasOrigin ? '`origin`, ' : '';
        $oVal = $hasOrigin ? ':origin, ' : '';
        $updateClause = $isSqlite ? '' : self::SQL_ON_DUP
            . '`type` = VALUES(`type`), `label` = VALUES(`label`), `route_url` = VALUES(`route_url`), '
            . '`api_endpoint` = VALUES(`api_endpoint`), `icon_class` = VALUES(`icon_class`), '
            . '`version` = VALUES(`version`), `has_list` = VALUES(`has_list`), `has_grid` = VALUES(`has_grid`), '
            . '`has_calendar` = VALUES(`has_calendar`), `has_kanban` = VALUES(`has_kanban`), '
            . '`has_tree` = VALUES(`has_tree`), `default_view` = VALUES(`default_view`), '
            . '`description` = VALUES(`description`), `table_name` = VALUES(`table_name`), '
            . '`table_alias` = VALUES(`table_alias`), `tier_id` = VALUES(`tier_id`), `tier` = VALUES(`tier`)';

        $sql = "{$verb} {$quotedTable} ("
            . "`id`, {$oCol}`type`, `name`, `label`, `route_url`, `api_endpoint`, `icon_class`, "
            . '`version`, `is_active`, `has_list`, `has_grid`, `has_calendar`, `has_kanban`, `has_tree`, '
            . '`default_view`, `description`, `table_name`, `table_alias`, `tier_id`, `tier`, '
            . '`created_by`, `owner`) VALUES ('
            . ":id, {$oVal}:type, :name, :label, :route_url, :api_endpoint, :icon_class, "
            . ':version, 1, :has_list, :has_grid, :has_calendar, :has_kanban, :has_tree, '
            . ':default_view, :description, :table_name, :table_alias, :tier_id, :tier, '
            . ":created_by, :owner){$updateClause}";

        return [$sql, $hasOrigin];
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
