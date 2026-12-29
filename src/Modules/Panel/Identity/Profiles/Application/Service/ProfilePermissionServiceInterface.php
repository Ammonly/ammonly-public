<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Profiles\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Identity\Profiles\Domain\Model\PermissionProfile;

/**
 * Profile Permission Application Service Contract.
 *
 * Defines use cases for managing module and field security for profiles.
 *
 * @package App\Modules\Panel\Identity\Profiles\Application\Service
 */
interface ProfilePermissionServiceInterface
{
    /**
     * Retrieves the profile aggregate entity by ID.
     *
     * @param int $profileId Profile identifier.
     * @return PermissionProfile|null Profile entity or null.
     */
    public function getProfile(int $profileId): ?PermissionProfile;

    /**
     * Builds comprehensive module & field permissions matrix for the specified profile.
     *
     * @param int         $profileId Profile identifier.
     * @param string|null $scope     Optional explicit scope filter ('admin', 'user', or null for auto).
     * @return array<string, mixed> Hierarchical permissions matrix.
     */
    public function buildPermissionMatrix(int $profileId, ?string $scope = null): array;

    /**
     * Builds comprehensive module & field permissions matrix for a user.
     *
     * @param int $userId Target user identifier.
     * @return array<string, mixed> Hierarchical permissions matrix for user.
     */
    public function buildUserPermissionMatrix(int $userId): array;

    /**
     * Determines whether a module belongs to the end-user user operational scope.
     *
     * @param string $moduleName Machine module name.
     * @return bool True if user operational module, false if admin/system/config module.
     */
    public function isUserModule(string $moduleName): bool;

    /**
     * Updates module-level permissions for a specific module in a profile.
     *
     * @param int    $profileId  Profile identifier.
     * @param string $moduleName Machine module name.
     * @param bool   $canView    View permission flag.
     * @param bool   $canCreate  Create permission flag.
     * @param bool   $canEdit    Edit permission flag.
     * @param bool   $canDelete  Delete permission flag.
     */
    public function updateModulePermission(
        int    $profileId,
        string $moduleName,
        bool   $canView,
        bool   $canCreate,
        bool   $canEdit,
        bool   $canDelete
    ): void;

    /**
     * Bulk updates a specific action permission across all modules for a profile.
     *
     * @param int    $profileId Target profile ID.
     * @param string $action    Target action ('view', 'create', 'edit', 'delete').
     * @param bool   $value     Permission value.
     */
    public function bulkUpdateModulePermission(int $profileId, string $action, bool $value): void;

    /**
     * Updates field-level security permission for a single field in a profile.
     *
     * @param int    $profileId  Profile identifier.
     * @param string $moduleName Machine module name.
     * @param string $fieldKey   Field key name.
     * @param string $permission String representation ('edit', 'view', 'hide').
     */
    public function updateFieldPermission(
        int    $profileId,
        string $moduleName,
        string $fieldKey,
        string $permission
    ): void;

    /**
     * Bulk updates all fields of a module to the specified permission level.
     *
     * @param int    $profileId  Target profile ID.
     * @param string $moduleName Machine module name.
     * @param string $permission Permission string ('edit', 'view', 'hide').
     */
    public function bulkUpdateFieldPermissions(
        int    $profileId,
        string $moduleName,
        string $permission
    ): void;

    /**
     * Updates permission for a specific action in a profile.
     *
     * @param int         $profileId   Profile identifier.
     * @param string      $actionName  Action name.
     * @param string|null $moduleName  Module name or null for global.
     * @param bool        $isPermitted Permission boolean flag.
     */
    public function updateActionPermission(
        int $profileId,
        string $actionName,
        ?string $moduleName,
        bool $isPermitted
    ): void;

    /**
     * Saves entire permission matrix (modules, fields, and actions) in an atomic operation.
     *
     * @param int                        $profileId Target profile ID.
     * @param list<array<string, mixed>> $modules   Module permissions list.
     * @param list<array<string, mixed>> $fields    Field permissions list.
     * @param list<array<string, mixed>> $actions   Action permissions list.
     */
    public function savePermissionMatrix(
        int   $profileId,
        array $modules,
        array $fields,
        array $actions = []
    ): void;

    /**
     * Retrieves all active permission profiles.
     *
     * @return list<PermissionProfile> List of active profiles.
     */
    public function getAllProfiles(): array;
}
