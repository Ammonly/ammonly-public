<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Installer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Contract\ModuleInstallerInterface;
use App\Core\Engine\Domain\Installer\ModuleManifest;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use InvalidArgumentException;
use PDO;
use UnexpectedValueException;

/**
 * Declarative, idempotent object-driven installer for domain modules and metadata.
 *
 * @package App\Core\Engine\Infrastructure\Installer
 */
final readonly class ObjectModuleInstaller implements ModuleInstallerInterface
{
    private const string PREFIX_PATTERN = '/^[phcs]_$/';

    private string $tablePrefix;

    /**
     * ObjectModuleInstaller constructor.
     *
     * @param string|null $tablePrefix Database table prefix (`p_`, `h_`, `c_`, or `s_`).
     */
    public function __construct(
        ?string $tablePrefix = null,
    ) {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (preg_match(self::PREFIX_PATTERN, $prefix) !== 1) {
            throw new InvalidArgumentException(
                sprintf('Invalid tier table prefix "%s". Expected one of p_, h_, c_, s_.', $prefix)
            );
        }
        $this->tablePrefix = $prefix;
    }

    /**
     * {@inheritdoc}
     */
    public function install(PDO $pdo, ModuleManifest $manifest): int
    {
        $this->assertPreflightRequirements($pdo, $manifest);

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }

        try {
            $resolver = new SqlModuleIdResolver($pdo, $this->tablePrefix);
            $preferredId = isset($manifest->options['preferred_id']) ? (int) $manifest->options['preferred_id'] : null;
            $moduleId = $resolver->allocateModuleId($manifest->name, $preferredId);

            $this->upsertModuleRecord($pdo, $manifest, $moduleId);
            $sectionMap = $this->upsertSections($pdo, $manifest, $moduleId);
            $this->upsertFields($pdo, $manifest, $moduleId, $sectionMap);
            $this->upsertWidgets($pdo, $manifest);

            if ($ownTx) {
                $pdo->commit();
            }

            return $moduleId;
        } catch (Exception $exception) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Validates preflight environment and version constraints.
     */
    private function assertPreflightRequirements(PDO $pdo, ModuleManifest $manifest): void
    {
        $minPhp = isset($manifest->requirements['min_php']) ? trim((string) $manifest->requirements['min_php']) : '';
        if ($minPhp !== '' && version_compare(PHP_VERSION, $minPhp, '<')) {
            throw new UnexpectedValueException(
                "Module '{$manifest->name}' requires PHP >= {$minPhp}, current is " . PHP_VERSION . '.'
            );
        }

        $allowDowngrade = (bool) ($manifest->requirements['allow_downgrade'] ?? true);
        if ($allowDowngrade) {
            return;
        }

        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');
        $stmt = $pdo->prepare("SELECT `version` FROM {$table} WHERE `name` = :name");
        $stmt->execute([':name' => $manifest->name]);
        $installedVersion = $stmt->fetchColumn();

        if (is_string($installedVersion) && $installedVersion !== ''
            && version_compare($manifest->version, $installedVersion, '<')
        ) {
            throw new UnexpectedValueException(
                "Downgrade of module '{$manifest->name}' from {$installedVersion} to {$manifest->version} is forbidden."
            );
        }
    }

    /**
     * {@inheritdoc}
     */
    public function uninstall(PDO $pdo, string $moduleName): bool
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');
        $stmt = $pdo->prepare("DELETE FROM {$table} WHERE `name` = :name");
        $stmt->execute([':name' => $moduleName]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Upserts core module definition record.
     */
    private function upsertModuleRecord(PDO $pdo, ModuleManifest $manifest, int $moduleId): void
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');
        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $sql = $isSqlite
            ? "INSERT INTO {$table} (`id`, `name`, `label`, `route_url`, `type`, `table_name`, `table_alias`, "
                . "`primary_key`, `icon_class`, `version`, `created_by`, `owner`) "
                . "VALUES (:id, :name, :label, :route, :type, :tbl, :alias, :pk, :icon, :ver, 1, 1) "
                . "ON CONFLICT(`id`) DO UPDATE SET `label` = excluded.`label`, `route_url` = excluded.`route_url`, "
                . "`version` = excluded.`version`, `table_name` = excluded.`table_name`, "
                . "`icon_class` = excluded.`icon_class`"
            : "INSERT INTO {$table} (`id`, `name`, `label`, `route_url`, `type`, `table_name`, `table_alias`, "
                . "`primary_key`, `icon_class`, `version`, `created_by`, `owner`) "
                . "VALUES (:id, :name, :label, :route, :type, :tbl, :alias, :pk, :icon, :ver, 1, 1) "
                . "ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `route_url` = VALUES(`route_url`), "
                . "`version` = VALUES(`version`), `table_name` = VALUES(`table_name`), "
                . "`icon_class` = VALUES(`icon_class`)";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':id'    => $moduleId,
            ':name'  => $manifest->name,
            ':label' => $manifest->label,
            ':route' => $manifest->routeUrl,
            ':type'  => $manifest->type,
            ':tbl'   => $manifest->tableName,
            ':alias' => $manifest->tableAlias,
            ':pk'    => $manifest->primaryKey,
            ':icon'  => $manifest->iconClass,
            ':ver'   => $manifest->version,
        ]);
    }

    /**
     * Upserts sections and returns name to ID mapping dictionary.
     *
     * @return array<string, int>
     */
    private function upsertSections(PDO $pdo, ModuleManifest $manifest, int $moduleId): array
    {
        if (empty($manifest->sections)) {
            return [];
        }

        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_section_records');
        $map = [];
        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';

        foreach ($manifest->sections as $sec) {
            $name = (string) $sec['name'];
            $label = (string) ($sec['label'] ?? $name);
            $order = (int) ($sec['sort_order'] ?? 10);
            $icon = isset($sec['icon_class']) ? (string) $sec['icon_class'] : null;

            $sql = $isSqlite
                ? "INSERT INTO {$table} (`module_id`, `name`, `label`, `sort_order`, `icon_class`, "
                    . "`created_by`, `owner`) VALUES (:mid, :name, :label, :sort, :icon, 1, 1) "
                    . "ON CONFLICT(`module_id`, `name`) DO UPDATE SET `label` = excluded.`label`, "
                    . "`sort_order` = excluded.`sort_order`"
                : "INSERT INTO {$table} (`module_id`, `name`, `label`, `sort_order`, `icon_class`, "
                    . "`created_by`, `owner`) VALUES (:mid, :name, :label, :sort, :icon, 1, 1) "
                    . "ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `sort_order` = VALUES(`sort_order`)";

            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':mid'   => $moduleId,
                ':name'  => $name,
                ':label' => $label,
                ':sort'  => $order,
                ':icon'  => $icon,
            ]);

            $idStmt = $pdo->prepare("SELECT `id` FROM {$table} WHERE `module_id` = :mid AND `name` = :name");
            $idStmt->execute([':mid' => $moduleId, ':name' => $name]);
            $map[$name] = (int) $idStmt->fetchColumn();
        }

        return $map;
    }

    /**
     * Upserts declarative field definitions for installed module.
     *
     * @param array<string, int> $sectionMap
     */
    private function upsertFields(PDO $pdo, ModuleManifest $manifest, int $moduleId, array $sectionMap): void
    {
        if (empty($manifest->fields)) {
            return;
        }

        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_field_records');
        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';

        $sql = $isSqlite
            ? "INSERT INTO {$table} (`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, "
                . "`is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`, `sort_order`, "
                . "`section_id`, `created_by`, `owner`) "
                . "VALUES (:mid, :fkey, :col, :label, :uitype, :sortable, :filter, :mand, :uniq, :sys, :order, "
                . ":sec, 1, 1) ON CONFLICT(`module_id`, `field_key`) DO UPDATE SET `label` = excluded.`label`, "
                . "`column_expression` = excluded.`column_expression`, `sort_order` = excluded.`sort_order`, "
                . "`section_id` = excluded.`section_id`"
            : "INSERT INTO {$table} (`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, "
                . "`is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`, `sort_order`, "
                . "`section_id`, `created_by`, `owner`) "
                . "VALUES (:mid, :fkey, :col, :label, :uitype, :sortable, :filter, :mand, :uniq, :sys, :order, "
                . ":sec, 1, 1) ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), "
                . "`column_expression` = VALUES(`column_expression`), `sort_order` = VALUES(`sort_order`), "
                . "`section_id` = VALUES(`section_id`)";

        $stmt = $pdo->prepare($sql);
        foreach ($manifest->fields as $f) {
            $fKey = (string) $f['field_key'];
            $col = (string) ($f['column_expression'] ?? "{$manifest->tableAlias}.{$fKey}");
            $label = (string) ($f['label'] ?? $fKey);
            $uiType = (int) ($f['uitype_id'] ?? 1001);
            $secName = (string) ($f['section'] ?? '');
            $secId = $sectionMap[$secName] ?? null;

            $stmt->execute([
                ':mid'      => $moduleId,
                ':fkey'     => $fKey,
                ':col'      => $col,
                ':label'    => $label,
                ':uitype'   => $uiType,
                ':sortable' => (int) ($f['is_sortable'] ?? 1),
                ':filter'   => (int) ($f['is_filterable'] ?? 1),
                ':mand'     => (int) ($f['is_mandatory'] ?? 0),
                ':uniq'     => (int) ($f['is_unique'] ?? 0),
                ':sys'      => (int) ($f['is_system'] ?? 0),
                ':order'    => (int) ($f['sort_order'] ?? 10),
                ':sec'      => $secId,
            ]);
        }
    }

    /**
     * Upserts declarative layout widgets defined in module manifest.
     */
    private function upsertWidgets(PDO $pdo, ModuleManifest $manifest): void
    {
        if (empty($manifest->widgets)) {
            return;
        }

        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_layout_widgets');
        $isSqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $sql = $isSqlite
            ? "INSERT INTO {$table} (`name`, `label`, `position`, `template_path`, `config_json`, "
                . "`sort_order`, `special_access`, `association_key`, `created_by`, `owner`) "
                . "VALUES (:name, :label, :pos, :tpl, :cfg, :sort, :access, :assoc, 1, 1) "
                . "ON CONFLICT(`name`) DO UPDATE SET `label` = excluded.`label`, `position` = excluded.`position`, "
                . "`template_path` = excluded.`template_path`, `config_json` = excluded.`config_json`, "
                . "`sort_order` = excluded.`sort_order`, `association_key` = excluded.`association_key`"
            : "INSERT INTO {$table} (`name`, `label`, `position`, `template_path`, `config_json`, "
                . "`sort_order`, `special_access`, `association_key`, `created_by`, `owner`) "
                . "VALUES (:name, :label, :pos, :tpl, :cfg, :sort, :access, :assoc, 1, 1) "
                . "ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `position` = VALUES(`position`), "
                . "`template_path` = VALUES(`template_path`), `config_json` = VALUES(`config_json`), "
                . "`sort_order` = VALUES(`sort_order`), `association_key` = VALUES(`association_key`)";

        $stmt = $pdo->prepare($sql);
        foreach ($manifest->widgets as $widget) {
            $name = (string) ($widget['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $stmt->execute([
                ':name'   => $name,
                ':label'  => (string) ($widget['label'] ?? $name),
                ':pos'    => (string) ($widget['position'] ?? 'sidebar_right'),
                ':tpl'    => (string) ($widget['template_path'] ?? ''),
                ':cfg'    => isset($widget['config_json']) ? (string) $widget['config_json'] : null,
                ':sort'   => (int) ($widget['sort_order'] ?? 10),
                ':access' => (int) ($widget['special_access'] ?? 1),
                ':assoc'  => isset($widget['association_key']) ? (string) $widget['association_key'] : null,
            ]);
        }
    }
}
