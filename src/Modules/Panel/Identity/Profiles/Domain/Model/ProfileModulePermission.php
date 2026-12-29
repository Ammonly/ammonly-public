<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Profiles\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Profile Module Permission Value Object.
 *
 * Encapsulates CRUD permissions and declarative MFA step-up requirements granted to a profile for a module.
 *
 * @package App\Modules\Panel\Identity\Profiles\Domain\Model
 */
final readonly class ProfileModulePermission
{
    public function __construct(
        public int    $profileId,
        public string $moduleName,
        public bool   $canView = true,
        public bool   $canCreate = true,
        public bool   $canEdit = true,
        public bool   $canDelete = true,
        public bool   $mfaCreate = false,
        public bool   $mfaEdit = false,
        public bool   $mfaDelete = false,
    ) {
    }

    public function requiresMfaForOperation(string $operation): bool
    {
        return match (strtolower(trim($operation))) {
            'create' => $this->mfaCreate,
            'edit', 'update' => $this->mfaEdit,
            'delete' => $this->mfaDelete,
            default => false,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'profile_id'  => $this->profileId,
            'module_name' => $this->moduleName,
            'can_view'    => $this->canView,
            'can_create'  => $this->canCreate,
            'can_edit'    => $this->canEdit,
            'can_delete'  => $this->canDelete,
            'mfa_create'  => $this->mfaCreate,
            'mfa_edit'    => $this->mfaEdit,
            'mfa_delete'  => $this->mfaDelete,
        ];
    }
}
