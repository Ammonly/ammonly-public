<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Profiles\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Identity\Profiles\Domain\Model\FieldPermissionType;
use App\Modules\Panel\Identity\Profiles\Domain\Model\PermissionProfile;
use App\Modules\Panel\Identity\Profiles\Domain\Model\ProfileFieldPermission;
use App\Modules\Panel\Identity\Profiles\Domain\Model\ProfileModulePermission;

/**
 * Profile Permission Repository Contract.
 *
 * Defines data access methods for managing functional profiles and module/field security.
 *
 * @package App\Modules\Panel\Identity\Profiles\Domain\Repository
 */
interface ProfilePermissionRepositoryInterface
{
    /**
     * Retrieves a permission profile by its primary key.
     *
     * @param int $profileId Profile identifier.
     * @return PermissionProfile|null Profile entity or null if not found.
     */
    public function getProfile(int $profileId): ?PermissionProfile;

    /**
     * Retrieves all active permission profiles.
     *
     * @return list<PermissionProfile> List of active profiles.
     */
    public function getAllProfiles(): array;

    /**
     * Retrieves all module permissions for a given profile.
     *
     * @param int $profileId Profile identifier.
     * @return array<string, ProfileModulePermission> Map of module permissions keyed by module name.
     */
    public function getModulePermissions(int $profileId): array;

    /**
     * Retrieves all field permissions for a given profile, optionally filtered by module.
     *
     * @param int         $profileId  Profile identifier.
     * @param string|null $moduleName Optional module filter.
     * @return array<string, ProfileFieldPermission> Map keyed by "module_name.field_key".
     */
    public function getFieldPermissions(int $profileId, ?string $moduleName = null): array;

    /**
     * Checks if a profile has view/read access to a module.
     *
     * @param int    $profileId  Profile identifier.
     * @param string $moduleName Machine module name.
     * @return bool True if permitted.
     */
    public function canViewModule(int $profileId, string $moduleName): bool;

    /**
     * Checks if a profile has create access to a module.
     *
     * @param int    $profileId  Profile identifier.
     * @param string $moduleName Machine module name.
     * @return bool True if permitted.
     */
    public function canCreateInModule(int $profileId, string $moduleName): bool;

    /**
     * Checks if a profile has edit/update access to a module.
     *
     * @param int    $profileId  Profile identifier.
     * @param string $moduleName Machine module name.
     * @return bool True if permitted.
     */
    public function canEditInModule(int $profileId, string $moduleName): bool;

    /**
     * Checks if a profile has delete access to a module.
     *
     * @param int    $profileId  Profile identifier.
     * @param string $moduleName Machine module name.
     * @return bool True if permitted.
     */
    public function canDeleteInModule(int $profileId, string $moduleName): bool;

    /**
     * Retrieves the permission type for a specific field within a module.
     *
     * @param int    $profileId  Profile identifier.
     * @param string $moduleName Machine module name.
     * @param string $fieldKey   Field key.
     * @return FieldPermissionType Assigned permission type (defaults to EDIT).
     */
    public function getFieldPermission(int $profileId, string $moduleName, string $fieldKey): FieldPermissionType;

    /**
     * Sets or updates CRUD permissions for a module within a profile.
     *
     * @param int    $profileId  Profile identifier.
     * @param string $moduleName Machine module name.
     * @param bool   $canView    View permission flag.
     * @param bool   $canCreate  Create permission flag.
     * @param bool   $canEdit    Edit permission flag.
     * @param bool   $canDelete  Delete permission flag.
     */
    public function setModulePermission(
        int    $profileId,
        string $moduleName,
        bool   $canView,
        bool   $canCreate,
        bool   $canEdit,
        bool   $canDelete
    ): void;

    /**
     * Bulk sets a specific action permission across all modules for a profile.
     *
     * @param int    $profileId Target profile ID.
     * @param string $action    Target action ('view', 'create', 'edit', 'delete').
     * @param bool   $value     Permission boolean value.
     */
    public function bulkSetModulePermission(int $profileId, string $action, bool $value): void;

    /**
     * Sets or updates the field-level security permission for a specific field.
     *
     * @param int                 $profileId  Profile identifier.
     * @param string              $moduleName Machine module name.
     * @param string              $fieldKey   Field key.
     * @param FieldPermissionType $permission Assigned permission type.
     */
    public function setFieldPermission(
        int                 $profileId,
        string              $moduleName,
        string              $fieldKey,
        FieldPermissionType $permission
    ): void;

    /**
     * Bulk sets the field-level security permission for all fields of a module.
     *
     * @param int                 $profileId  Profile identifier.
     * @param string              $moduleName Machine module name.
     * @param FieldPermissionType $permission Assigned permission type.
     */
    public function bulkSetFieldPermissions(
        int                 $profileId,
        string              $moduleName,
        FieldPermissionType $permission
    ): void;

    /**
     * Retrieves all action permissions for a given profile.
     *
     * @param int $profileId Profile identifier.
     * @return array<string, bool> Map keyed by "module_name.action_name" or "global.action_name".
     */
    public function getActionPermissions(int $profileId): array;

    /**
     * Checks if a profile has permission to execute an action.
     *
     * @param int         $profileId  Profile identifier.
     * @param string      $actionName Action technical name.
     * @param string|null $moduleName Optional module name (null for global actions).
     * @return bool|null True/false if explicitly configured in profile, null if unconfigured.
     */
    public function canActionInProfile(int $profileId, string $actionName, ?string $moduleName = null): ?bool;

    /**
     * Sets or updates permission for an action in a profile.
     *
     * @param int         $profileId   Profile identifier.
     * @param string      $actionName  Action technical name.
     * @param string|null $moduleName  Optional module name (null for global actions).
     * @param bool        $isPermitted Permission flag.
     */
    public function setActionPermission(
        int $profileId,
        string $actionName,
        ?string $moduleName,
        bool $isPermitted
    ): void;

    /**
     * Saves entire permission matrix (modules, fields, and actions) in an atomic transaction.
     *
     * @param int                        $profileId Target profile ID.
     * @param list<array<string, mixed>> $modules   Module permissions list.
     * @param list<array<string, mixed>> $fields    Field permissions list.
     * @param list<array<string, mixed>> $actions   Action permissions list.
     */
    public function saveMatrix(int $profileId, array $modules, array $fields, array $actions = []): void;

    /**
     * Copies all functional and field-level permissions from source profile to target profile.
     *
     * @param int $sourceProfileId Source profile identifier.
     * @param int $targetProfileId Target profile identifier.
     */
    public function copyPermissions(int $sourceProfileId, int $targetProfileId): void;

    /**
     * Explicitly invalidates any in-memory or runtime cache for a profile.
     *
     * @param int $profileId Profile identifier.
     */
    public function invalidateCache(int $profileId): void;
}
