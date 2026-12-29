<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Profiles\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Modules\Panel\Identity\Profiles\Domain\Model\FieldPermissionType;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfileMetadataQueryRepositoryInterface;
use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfileMetadataQueryRepository;
use PDO;

/**
 * Batch loads and formats module field metadata and builds superuser matrices.
 *
 * @package App\Modules\Panel\Identity\Profiles\Application\Service
 * @phpstan-import-type BatchFieldItem from ProfileMetadataQueryRepositoryInterface
 */
final readonly class ProfileMetadataFieldBatchLoader
{
    private ProfileMetadataQueryRepositoryInterface $queryRepository;

    public function __construct(
        private MetadataRepositoryInterface $metadata,
        PDO|ProfileMetadataQueryRepositoryInterface|null $pdo = null,
        ?string $tablePrefix = null,
    ) {
        $this->queryRepository = $pdo instanceof ProfileMetadataQueryRepositoryInterface
            ? $pdo
            : new SqlProfileMetadataQueryRepository($pdo, $tablePrefix);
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
        array $fieldPerms,
    ): array {
        if (isset($batchFields[$moduleId])) {
            return $this->buildFieldItemsFromBatch($moduleName, $batchFields[$moduleId], $fieldPerms);
        }

        return $this->buildFieldItems($moduleName, $this->metadata->findFields($moduleId), $fieldPerms);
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
                'is_workspace' => $tier->hasCapability('workspace'),
                'is_crm'       => $tier->hasCapability('workspace'),
                'is_helpdesk'  => $tier->hasCapability('company_isolation'),
                'is_cms'       => $tier->hasCapability('cms'),
                'is_shop'      => $tier->hasCapability('cms'),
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

        foreach ($this->metadata->findFields($module->id) as $field) {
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

    /** @return array<int, list<BatchFieldItem>> */
    public function fetchAllFieldsGroupedByModule(): array
    {
        return $this->queryRepository->fetchAllFieldsGroupedByModule();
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

    /** @return array<string, list<array<string, mixed>>> */
    public function fetchRegisteredActions(): array
    {
        return $this->queryRepository->fetchRegisteredActions();
    }

    /**
     * @param list<array<string, mixed>> $allActions
     * @param array<string, bool>        $actionPerms
     * @param array<string, bool>        $actionMfa
     * @return list<array<string, mixed>>
     */
    public function resolveModuleActions(
        ModuleMetadata $module,
        array $allActions,
        array $actionPerms,
        array $actionMfa = [],
    ): array {
        $items = [];
        $moduleName = $module->name;
        $isCrud = $module->type === 'crud';
        foreach ($allActions as $act) {
            $category = (string) ($act['category'] ?? '');
            $targetType = (string) ($act['target_type'] ?? '');
            if ($category === 'system' || $category === 'webmail' || $targetType === 'global') {
                continue;
            }
            $explicit = $this->isExplicitlyBoundToModule($act, $module->id);
            if (($category === 'grid_widget' && !$module->hasGrid)
                || (!$isCrud && $category !== 'grid_widget' && !$explicit)
                || !$this->actionAppliesToModule($act, $module->id)
            ) {
                continue;
            }

            $name = (string) ($act['name'] ?? '');
            $permitted = $actionPerms["{$moduleName}.{$name}"] ?? ($actionPerms["global.{$name}"] ?? false);
            $reqMfa = $actionMfa["{$moduleName}.{$name}"] ?? ($actionMfa["global.{$name}"] ?? false);
            $items[] = [
                'name' => $name, 'action_name' => $name, 'label' => (string) ($act['label'] ?? $name),
                'category' => $category, 'icon_class' => (string) ($act['icon_class'] ?? 'bi bi-lightning'),
                'is_permitted' => $permitted, 'is_granted' => $permitted, 'require_mfa' => $reqMfa,
            ];
        }

        return $items;
    }

    /**
     * @param list<array<string, mixed>> $allActions
     * @param array<string, bool>        $actionPerms
     * @param array<string, bool>        $actionMfa
     * @return list<array<string, mixed>>
     */
    public function resolveWebmailActions(array $allActions, array $actionPerms, array $actionMfa = []): array
    {
        $items = [];
        foreach ($allActions as $act) {
            $cat = (string) ($act['category'] ?? '');
            $name = (string) ($act['name'] ?? '');
            if ($name === '' || ($cat !== 'webmail' && !str_starts_with($name, 'webmail_'))) {
                continue;
            }
            $permitted = $actionPerms["global.{$name}"] ?? ($actionPerms["webmail.{$name}"] ?? false);
            $reqMfa = $actionMfa["global.{$name}"] ?? ($actionMfa["webmail.{$name}"] ?? false);
            $items[] = [
                'name' => $name, 'action_name' => $name, 'label' => (string) ($act['label'] ?? $name),
                'category' => 'webmail', 'icon_class' => (string) ($act['icon_class'] ?? 'bi bi-envelope-at'),
                'is_permitted' => $permitted, 'is_granted' => $permitted, 'require_mfa' => $reqMfa,
            ];
        }

        return $items;
    }

    /**
     * @param list<array<string, mixed>> $allActions
     * @param array<string, bool>        $actionPerms
     * @param array<string, bool>        $actionMfa
     * @return list<array<string, mixed>>
     */
    public function resolveOtherActions(array $allActions, array $actionPerms, array $actionMfa = []): array
    {
        $items = [];
        foreach ($allActions as $act) {
            $cat = (string) ($act['category'] ?? '');
            $name = (string) ($act['name'] ?? '');
            if ($name === '' || $cat === 'webmail' || str_starts_with($name, 'webmail_')
                || ($cat !== 'system' && ($act['target_type'] ?? '') !== 'global')
            ) {
                continue;
            }
            $permitted = $actionPerms["global.{$name}"] ?? false;
            $reqMfa = $actionMfa["global.{$name}"] ?? false;
            $items[] = [
                'name' => $name, 'action_name' => $name, 'label' => (string) ($act['label'] ?? $name),
                'category' => 'system', 'icon_class' => (string) ($act['icon_class'] ?? 'bi bi-gear'),
                'is_permitted' => $permitted, 'is_granted' => $permitted, 'require_mfa' => $reqMfa,
            ];
        }

        return $items;
    }

    /** @param array<string, mixed> $act */
    private function actionAppliesToModule(array $act, int $moduleId): bool
    {
        $actModId = isset($act['module_id']) && $act['module_id'] !== '' ? (int) $act['module_id'] : null;
        $targets = $this->parseTargetModuleIds($act['target_module_ids'] ?? null);

        return ($actModId === null && $targets === [])
            || $actModId === $moduleId
            || in_array($moduleId, $targets, true);
    }

    /** @param array<string, mixed> $act */
    private function isExplicitlyBoundToModule(array $act, int $moduleId): bool
    {
        $actModId = isset($act['module_id']) && $act['module_id'] !== '' ? (int) $act['module_id'] : null;
        $targets = $this->parseTargetModuleIds($act['target_module_ids'] ?? null);

        return $actModId === $moduleId || in_array($moduleId, $targets, true);
    }

    /** @return list<int> */
    private function parseTargetModuleIds(mixed $rawTargets): array
    {
        $decoded = is_string($rawTargets) && trim($rawTargets) !== '' ? json_decode($rawTargets, true) : $rawTargets;

        return is_array($decoded)
            ? array_values(array_filter(array_map('intval', $decoded), static fn(int $id): bool => $id > 0))
            : [];
    }
}
