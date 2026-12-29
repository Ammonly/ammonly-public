<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Profiles\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Profile Field Permission Value Object.
 *
 * Encapsulates the field-level security permission for a specific field within a module.
 *
 * @package App\Modules\Panel\Identity\Profiles\Domain\Model
 */
final readonly class ProfileFieldPermission
{
    /**
     * ProfileFieldPermission constructor.
     *
     * @param int                 $profileId   Profile identifier.
     * @param string              $moduleName  Machine-readable module name.
     * @param string              $fieldKey    Field key name.
     * @param FieldPermissionType $permission  Assigned permission level (edit, view, hide).
     */
    public function __construct(
        public int                 $profileId,
        public string              $moduleName,
        public string              $fieldKey,
        public FieldPermissionType $permission = FieldPermissionType::EDIT,
    ) {
    }

    /**
     * Converts value object to array.
     *
     * @return array<string, mixed> Associative representation.
     */
    public function toArray(): array
    {
        return [
            'profile_id'  => $this->profileId,
            'module_name' => $this->moduleName,
            'field_key'   => $this->fieldKey,
            'permission'  => $this->permission->value,
        ];
    }
}
