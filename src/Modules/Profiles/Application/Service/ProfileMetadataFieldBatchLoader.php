<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Profiles\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Modules\Profiles\Domain\Model\FieldPermissionType;
use PDO;
use Exception;

/**
 * Batch loads and formats module field metadata and builds superuser matrices.
 *
 * @package App\Modules\Profiles\Application\Service
 * @phpstan-type BatchFieldItem array{id: int, field_key: string, label: string, uitype_name: string, is_system: bool}
 */
final readonly class ProfileMetadataFieldBatchLoader
{
    private string $tablePrefix;

    public function __construct(
        private MetadataRepositoryInterface $metadata,
        private ?PDO $pdo = null,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix
            ?? (new \App\Core\Tier\Application\Service\TierPrefixResolver())->resolvePrefix();
    }

    /**
     * Resolves field items for module matrix row.
     *
     * @param array<int, list<BatchFieldItem>> $batchFields Preloaded fields grouped by module.
     * @param array<string, mixed>             $fieldPerms  Preloaded field permissions.
     * @return list<array<string, mixed>>
     */
    public function resolveModuleFieldItems(
        string $moduleName,
        int $moduleId,
        array $batchFields,
        array $fieldPerms
    ): array {
        if (isset($batchFields[$moduleId])) {
            return $this->buildFieldItemsFromBatch(
                $moduleName,
                $batchFields[$moduleId],
                $fieldPerms
            );
        }

        $fields = $this->metadata->findFields($moduleId);
        return $this->buildFieldItems($moduleName, $fields, $fieldPerms);
    }

    /**
     * Builds full access permissions matrix for a superuser.
     *
     * @return list<array<string, mixed>> Modules list with full permissions.
     */
    public function buildSuperuserMatrix(): array
    {
        $modules = $this->metadata->findAllActiveModules();
        $batchFields = $this->fetchAllFieldsGroupedByModule();
        $matrix = [];
        $seen = [];

        foreach ($modules as $module) {
            if (isset($seen[$module->id])) {
                continue;
            }
            $seen[$module->id] = true;

            $fieldItems = $this->buildSuperuserFieldItems($module, $batchFields);
            $tier = $module->getTier();

            $matrix[] = [
                'module_id'    => $module->id,
                'name'         => $module->name,
                'module_name'  => $module->name,
                'label'        => $module->label,
                'icon'         => $module->getIconClass(),
                'icon_class'   => $module->getIconClass(),
                'type'         => $module->type,
                'tier_id'      => $tier->tierId(),
                'tier'         => $tier->value,
                'scope'        => $tier->value,
                'is_panel'     => $tier->isControlPlane(),
                'is_crm'       => $tier->hasCapability('crm'),
                'is_helpdesk'  => $tier->hasCapability('helpdesk'),
                'is_shop'      => $tier->isStorefront(),
                'can_view'     => true,
                'can_create'   => true,
                'can_edit'     => true,
                'can_delete'   => true,
                'fields_count' => count($fieldItems),
                'fields'       => $fieldItems,
            ];
        }

        return $matrix;
    }

    /**
     * @param array<int, list<BatchFieldItem>> $batchFields
     * @return list<array<string, mixed>>
     */
    private function buildSuperuserFieldItems(ModuleMetadata $module, array $batchFields): array
    {
        $fieldItems = [];
        if (isset($batchFields[$module->id])) {
            foreach ($batchFields[$module->id] as $f) {
                $fieldItems[] = [
                    'field_id'   => $f['id'],
                    'field_key'  => $f['field_key'],
                    'label'      => $f['label'],
                    'permission' => FieldPermissionType::EDIT->value,
                    'is_system'  => $f['is_system'],
                ];
            }
            return $fieldItems;
        }

        $fields = $this->metadata->findFields($module->id);
        foreach ($fields as $field) {
            $fieldItems[] = [
                'field_id'   => $field->id,
                'field_key'  => $field->fieldKey,
                'label'      => $field->label,
                'permission' => FieldPermissionType::EDIT->value,
                'is_system'  => $field->isSystem,
            ];
        }
        return $fieldItems;
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $fieldPerms
     * @return list<array<string, mixed>>
     */
    public function buildFieldItems(string $moduleName, array $fields, array $fieldPerms): array
    {
        $items = [];
        foreach ($fields as $field) {
            $compositeKey = $moduleName . '.' . $field->fieldKey;
            $perm = isset($fieldPerms[$compositeKey])
                ? $fieldPerms[$compositeKey]->permission->value
                : FieldPermissionType::HIDE->value;

            $items[] = [
                'field_key'   => $field->fieldKey,
                'label'       => $field->label,
                'uitype_name' => $field->uitypeName,
                'is_system'   => $field->isSystem,
                'permission'  => $perm,
            ];
        }

        return $items;
    }

    /**
     * @return array<int, list<BatchFieldItem>>
     */
    public function fetchAllFieldsGroupedByModule(): array
    {
        $rows = $this->executeFieldMetadataQuery();
        if ($rows === []) {
            return [];
        }

        $grouped = [];
        foreach ($rows as $row) {
            $modId = (int) ($row['module_id'] ?? 0);
            $grouped[$modId][] = [
                'id'          => (int) ($row['id'] ?? 0),
                'field_key'   => (string) ($row['field_key'] ?? ''),
                'label'       => (string) ($row['label'] ?? ''),
                'uitype_name' => (string) ($row['uitype_name'] ?? 'Text'),
                'is_system'   => (bool) ($row['is_system'] ?? 0),
            ];
        }

        return $grouped;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function executeFieldMetadataQuery(): array
    {
        if ($this->pdo === null) {
            return [];
        }

        try {
            $fTable = \App\Core\Database\Security\SqlIdentifierValidator::quote(
                $this->tablePrefix . 'core_field_records'
            );
            $uTable = \App\Core\Database\Security\SqlIdentifierValidator::quote(
                $this->tablePrefix . 'core_uitype_records'
            );
            $stmt = $this->pdo->prepare(
                'SELECT `f`.`id`, `f`.`module_id`, `f`.`field_key`, `f`.`label`, `f`.`is_system`, '
                . '`u`.`name` AS `uitype_name` '
                . "FROM {$fTable} `f` "
                . "JOIN {$uTable} `u` ON `u`.`id` = `f`.`uitype_id` "
                . 'ORDER BY `f`.`sort_order` ASC, `f`.`id` ASC'
            );
            $stmt->execute();

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('[ProfileMetadataFieldBatchLoader] field metadata query failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @param list<BatchFieldItem> $fields
     * @param array<string, mixed> $fieldPerms
     * @return list<array<string, mixed>>
     */
    public function buildFieldItemsFromBatch(string $moduleName, array $fields, array $fieldPerms): array
    {
        $items = [];
        foreach ($fields as $field) {
            $compositeKey = $moduleName . '.' . $field['field_key'];
            $perm = isset($fieldPerms[$compositeKey])
                ? $fieldPerms[$compositeKey]->permission->value
                : FieldPermissionType::HIDE->value;

            $items[] = [
                'field_key'   => $field['field_key'],
                'label'       => $field['label'],
                'uitype_name' => $field['uitype_name'],
                'is_system'   => $field['is_system'],
                'permission'  => $perm,
            ];
        }

        return $items;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    public function fetchRegisteredActions(): array
    {
        if ($this->pdo === null) {
            return [];
        }

        $rows = $this->queryActionTable($this->tablePrefix . 'core_action_records');
        $byPrefix = $rows !== [] ? [$this->tablePrefix => $rows] : [];
        $byPrefix['default'] = $rows;

        return $byPrefix;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function queryActionTable(string $table): array
    {
        if ($this->pdo === null) {
            return [];
        }

        $quotedTable = \App\Core\Database\Security\SqlIdentifierValidator::quote($table);
        $primarySql = 'SELECT `id`, `module_id`, `target_module_ids`, `name`, `label`, `category`, '
            . "`target_type`, `icon_class` FROM {$quotedTable} "
            . 'WHERE `is_active` = 1 ORDER BY `sort_order` ASC, `id` ASC';
        $fallbackSql = 'SELECT `id`, `module_id`, `name`, `label`, `category`, `target_type`, `icon_class` '
            . "FROM {$quotedTable} WHERE `is_active` = 1 ORDER BY `sort_order` ASC, `id` ASC";

        return $this->fetchActionRows($primarySql) ?? $this->fetchActionRows($fallbackSql) ?? [];
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private function fetchActionRows(string $sql): ?array
    {
        if ($this->pdo === null) {
            return null;
        }
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute();

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log($e->getMessage());

            return null;
        }
    }
}
