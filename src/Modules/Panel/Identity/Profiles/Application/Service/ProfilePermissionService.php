<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Profiles\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Modules\Panel\Identity\Profiles\Domain\Model\FieldPermissionType;
use App\Modules\Panel\Identity\Profiles\Domain\Model\PermissionProfile;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use PDO;

/**
 * Profile Permission Application Service.
 *
 * Coordinates functional security across modules and fields, preparing composite data matrices
 * and applying bulk permission updates. Delegates matrix compilation and mutation handling.
 *
 * @package App\Modules\Panel\Identity\Profiles\Application\Service
 */
final class ProfilePermissionService implements ProfilePermissionServiceInterface
{
    private ProfileMatrixCompiler $compiler;
    private ProfilePermissionMutationHandler $mutationHandler;

    public function __construct(
        private readonly ProfilePermissionRepositoryInterface $profileRepo,
        private readonly MetadataRepositoryInterface          $metadata,
        private readonly ?PDO                                 $pdo = null,
        ?ProfileMatrixCompiler                                $compiler = null,
        ?ProfilePermissionMutationHandler                     $mutationHandler = null
    ) {
        $this->compiler = $compiler ?? new ProfileMatrixCompiler(
            $this->profileRepo,
            $this->metadata,
            $this->pdo
        );
        $this->mutationHandler = $mutationHandler ?? new ProfilePermissionMutationHandler(
            $this->profileRepo
        );
    }

    /**
     * Clears compiled matrix static in-memory cache.
     */
    public static function clearCompiledMatrixCache(): void
    {
        ProfileMatrixCompiler::clearCompiledMatrixCache();
    }

    /**
     * Retrieves the profile aggregate entity by ID.
     */
    public function getProfile(int $profileId): ?PermissionProfile
    {
        return $this->profileRepo->getProfile($profileId);
    }

    /**
     * Builds complete permission matrix for the profile detail tab.
     *
     * @return array<string, mixed>
     */
    public function buildPermissionMatrix(int $profileId, ?string $scope = null): array
    {
        return $this->compiler->buildPermissionMatrix($profileId, $scope);
    }

    /**
     * {@inheritdoc}
     */
    public function buildUserPermissionMatrix(int $userId): array
    {
        return $this->compiler->buildUserPermissionMatrix($userId);
    }

    /**
     * Determines whether a module belongs to the CRM operational tier.
     */
    public function isUserModule(string $moduleName): bool
    {
        return SqlModuleCatalogReader::findModuleTier($moduleName, $this->pdo)?->hasCapability('workspace') ?? false;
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
        $this->mutationHandler->updateModulePermission(
            $profileId,
            $moduleName,
            $canView,
            $canCreate,
            $canEdit,
            $canDelete
        );
    }

    public function updateModuleMfaPermissions(
        int $profileId,
        string $moduleName,
        bool $mfaCreate,
        bool $mfaEdit,
        bool $mfaDelete,
    ): void {
        $this->mutationHandler->updateModuleMfaPermissions($profileId, $moduleName, $mfaCreate, $mfaEdit, $mfaDelete);
    }

    /**
     * Bulk updates a specific action permission across all modules.
     */
    public function bulkUpdateModulePermission(int $profileId, string $action, bool $value): void
    {
        $this->mutationHandler->bulkUpdateModulePermission($profileId, $action, $value);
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
        $this->mutationHandler->updateFieldPermission($profileId, $moduleName, $fieldKey, $permission);
    }

    /**
     * Bulk updates all fields of a module to the same permission level.
     */
    public function bulkUpdateFieldPermissions(
        int    $profileId,
        string $moduleName,
        string $permission
    ): void {
        $this->mutationHandler->bulkUpdateFieldPermissions($profileId, $moduleName, $permission);
    }

    /**
     * Updates permission for a specific action in a profile.
     */
    public function updateActionPermission(
        int    $profileId,
        string $actionName,
        ?string $moduleName,
        bool   $isPermitted
    ): void {
        $this->mutationHandler->updateActionPermission($profileId, $actionName, $moduleName, $isPermitted);
    }

    public function updateActionMfaPermission(
        int $profileId,
        string $actionName,
        ?string $moduleName,
        bool $requireMfa,
    ): void {
        $this->mutationHandler->updateActionMfaPermission($profileId, $actionName, $moduleName, $requireMfa);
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
        $this->mutationHandler->savePermissionMatrix($profileId, $modules, $fields, $actions);
    }

    /**
     * Checks if a profile has view access to a module.
     */
    public function canViewModule(int $profileId, string $moduleName): bool
    {
        return $this->profileRepo->canViewModule($profileId, $moduleName);
    }

    /**
     * Checks if a profile has create access to a module.
     */
    public function canCreateInModule(int $profileId, string $moduleName): bool
    {
        return $this->profileRepo->canCreateInModule($profileId, $moduleName);
    }

    /**
     * Checks if a profile has edit access to a module.
     */
    public function canEditInModule(int $profileId, string $moduleName): bool
    {
        return $this->profileRepo->canEditInModule($profileId, $moduleName);
    }

    /**
     * Checks if a profile has delete access to a module.
     */
    public function canDeleteInModule(int $profileId, string $moduleName): bool
    {
        return $this->profileRepo->canDeleteInModule($profileId, $moduleName);
    }

    /**
     * Gets field permission type for a field.
     */
    public function getFieldPermission(int $profileId, string $moduleName, string $fieldKey): FieldPermissionType
    {
        return $this->profileRepo->getFieldPermission($profileId, $moduleName, $fieldKey);
    }

    /**
     * @inheritDoc
     */
    public function getAllProfiles(): array
    {
        return $this->profileRepo->getAllProfiles();
    }
}
