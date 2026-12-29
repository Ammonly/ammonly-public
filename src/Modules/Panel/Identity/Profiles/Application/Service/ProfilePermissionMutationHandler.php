<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Profiles\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Identity\Profiles\Domain\Model\FieldPermissionType;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfileMfaPermissionRepositoryInterface;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;

/**
 * Handles mutations, updates, and persistence of profile module and field permissions.
 *
 * @package App\Modules\Panel\Identity\Profiles\Application\Service
 */
final readonly class ProfilePermissionMutationHandler
{
    private const string ERR_INVALID_FIELD_PERM = 'Invalid field permission value.';
    public function __construct(
        private ProfilePermissionRepositoryInterface $profileRepo
    ) {
    }

    /**
     * Updates permission flags for a specific module.
     */
    public function updateModulePermission(
        int    $profileId,
        string $moduleName,
        bool   $canView,
        bool   $canCreate,
        bool   $canEdit,
        bool   $canDelete
    ): void {
        ProfileMatrixCompiler::clearCompiledMatrixCache();

        if ($canDelete) {
            $canEdit = true;
            $canView = true;
        }
        if ($canEdit) {
            $canView = true;
        }
        if (!$canView) {
            $canEdit = false;
            $canDelete = false;
        }
        if (!$canEdit) {
            $canDelete = false;
        }

        $this->profileRepo->setModulePermission(
            $profileId,
            $moduleName,
            $canView,
            $canCreate,
            $canEdit,
            $canDelete
        );
    }

    /**
     * Bulk updates a specific action permission across all modules.
     */
    public function bulkUpdateModulePermission(int $profileId, string $action, bool $value): void
    {
        ProfileMatrixCompiler::clearCompiledMatrixCache();

        $this->profileRepo->bulkSetModulePermission($profileId, $action, $value);

        if ($action === 'delete' && $value) {
            $this->profileRepo->bulkSetModulePermission($profileId, 'edit', true);
            $this->profileRepo->bulkSetModulePermission($profileId, 'view', true);
        } elseif ($action === 'edit' && $value) {
            $this->profileRepo->bulkSetModulePermission($profileId, 'view', true);
        } elseif ($action === 'view' && !$value) {
            $this->profileRepo->bulkSetModulePermission($profileId, 'edit', false);
            $this->profileRepo->bulkSetModulePermission($profileId, 'delete', false);
        } elseif ($action === 'edit' && !$value) {
            $this->profileRepo->bulkSetModulePermission($profileId, 'delete', false);
        }
    }

    /**
     * Updates field-level security permission for a specific field.
     */
    public function updateFieldPermission(
        int    $profileId,
        string $moduleName,
        string $fieldKey,
        string $permission
    ): void {
        ProfileMatrixCompiler::clearCompiledMatrixCache();

        $permType = FieldPermissionType::tryFrom($permission);
        if ($permType === null) {
            throw new \InvalidArgumentException(self::ERR_INVALID_FIELD_PERM);
        }
        $this->profileRepo->setFieldPermission($profileId, $moduleName, $fieldKey, $permType);
    }

    /**
     * Bulk updates all fields of a module to the same permission level.
     */
    public function bulkUpdateFieldPermissions(
        int    $profileId,
        string $moduleName,
        string $permission
    ): void {
        ProfileMatrixCompiler::clearCompiledMatrixCache();

        $permType = FieldPermissionType::tryFrom($permission);
        if ($permType === null) {
            throw new \InvalidArgumentException(self::ERR_INVALID_FIELD_PERM);
        }
        $this->profileRepo->bulkSetFieldPermissions($profileId, $moduleName, $permType);
    }

    /**
     * Updates permission for a specific action in a profile.
     */
    public function updateActionPermission(
        int $profileId,
        string $actionName,
        ?string $moduleName,
        bool $isPermitted
    ): void {
        ProfileMatrixCompiler::clearCompiledMatrixCache();
        $this->profileRepo->setActionPermission($profileId, $actionName, $moduleName, $isPermitted);
    }

    public function updateModuleMfaPermissions(
        int $profileId,
        string $moduleName,
        bool $mfaCreate,
        bool $mfaEdit,
        bool $mfaDelete,
    ): void {
        ProfileMatrixCompiler::clearCompiledMatrixCache();
        if ($this->profileRepo instanceof ProfileMfaPermissionRepositoryInterface) {
            $this->profileRepo->setModuleMfaPermissions($profileId, $moduleName, $mfaCreate, $mfaEdit, $mfaDelete);
        }
    }

    public function updateActionMfaPermission(
        int $profileId,
        string $actionName,
        ?string $moduleName,
        bool $requireMfa,
    ): void {
        ProfileMatrixCompiler::clearCompiledMatrixCache();
        if ($this->profileRepo instanceof ProfileMfaPermissionRepositoryInterface) {
            $this->profileRepo->setActionMfaPermission($profileId, $actionName, $moduleName, $requireMfa);
        }
    }

    /**
     * Saves entire permission matrix (modules, fields, and actions) in an atomic operation.
     *
     * @param list<array<string, mixed>> $modules
     * @param list<array<string, mixed>> $fields
     * @param list<array<string, mixed>> $actions
     */
    public function savePermissionMatrix(
        int   $profileId,
        array $modules,
        array $fields,
        array $actions = []
    ): void {
        ProfileMatrixCompiler::clearCompiledMatrixCache();

        $sanitizedModules = [];
        foreach ($modules as $m) {
            $sanitizedModules[] = $this->sanitizeModulePermission($m);
        }

        $sanitizedFields = [];
        foreach ($fields as $f) {
            $sanitizedFields[] = $this->sanitizeFieldPermission($f);
        }

        $sanitizedActions = [];
        foreach ($actions as $a) {
            $sanitizedActions[] = [
                'module_name'  => isset($a['module_name']) && $a['module_name'] !== ''
                    ? (string) $a['module_name']
                    : null,
                'action_name'  => (string) ($a['action_name'] ?? ''),
                'is_permitted' => (bool) ($a['is_permitted'] ?? $a['is_granted'] ?? false),
                'require_mfa'  => (bool) ($a['require_mfa'] ?? false),
            ];
        }

        $this->profileRepo->saveMatrix($profileId, $sanitizedModules, $sanitizedFields, $sanitizedActions);
    }

    /**
     * Sanitizes module permission row.
     *
     * @param array<string, mixed> $m
     * @return array<string, bool|string>
     */
    public function sanitizeModulePermission(array $m): array
    {
        $canView = (bool) ($m['can_view'] ?? false);
        $canCreate = (bool) ($m['can_create'] ?? false);
        $canEdit = (bool) ($m['can_edit'] ?? false);
        $canDelete = (bool) ($m['can_delete'] ?? false);
        $mfaCreate = (bool) ($m['mfa_create'] ?? false);
        $mfaEdit = (bool) ($m['mfa_edit'] ?? false);
        $mfaDelete = (bool) ($m['mfa_delete'] ?? false);
        $isCrud = (bool) ($m['is_crud'] ?? true);

        if (!$isCrud) {
            return [
                'module_name' => (string) ($m['module_name'] ?? ''),
                'can_view'    => $canView,
                'can_create'  => false,
                'can_edit'    => false,
                'can_delete'  => false,
                'mfa_create'  => false,
                'mfa_edit'    => false,
                'mfa_delete'  => false,
            ];
        }

        if ($canDelete) {
            $canEdit = true;
            $canView = true;
        }
        if ($canEdit) {
            $canView = true;
        }
        if (!$canView) {
            $canEdit = false;
            $canDelete = false;
        }
        if (!$canEdit) {
            $canDelete = false;
        }

        return [
            'module_name' => (string) ($m['module_name'] ?? ''),
            'can_view'    => $canView,
            'can_create'  => $canCreate,
            'can_edit'    => $canEdit,
            'can_delete'  => $canDelete,
            'mfa_create'  => $canCreate && $mfaCreate,
            'mfa_edit'    => $canEdit && $mfaEdit,
            'mfa_delete'  => $canDelete && $mfaDelete,
        ];
    }

    /**
     * Sanitizes field permission row.
     *
     * @param array<string, mixed> $f
     * @return array{module_name: string, field_key: string, permission: FieldPermissionType}
     */
    public function sanitizeFieldPermission(array $f): array
    {
        $rawPerm = (string) ($f['permission'] ?? '');
        $permType = FieldPermissionType::tryFrom($rawPerm);
        if ($permType === null) {
            throw new \InvalidArgumentException(self::ERR_INVALID_FIELD_PERM);
        }

        return [
            'module_name' => (string) ($f['module_name'] ?? ''),
            'field_key'   => (string) ($f['field_key'] ?? ''),
            'permission'  => $permType,
        ];
    }
}
