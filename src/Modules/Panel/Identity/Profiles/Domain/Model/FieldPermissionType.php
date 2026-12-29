<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Profiles\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Field Permission Type Enum.
 *
 * Defines the access level for a specific field within a permission profile.
 *
 * @package App\Modules\Panel\Identity\Profiles\Domain\Model
 */
enum FieldPermissionType: string
{
    case EDIT = 'edit';
    case VIEW = 'view';
    case HIDE = 'hide';

    /**
     * Checks whether the field is editable (read/write).
     *
     * @return bool True if field is editable.
     */
    public function isEditable(): bool
    {
        return $this === self::EDIT;
    }

    /**
     * Checks whether the field is visible (view or edit).
     *
     * @return bool True if field can be seen.
     */
    public function isVisible(): bool
    {
        return $this === self::EDIT || $this === self::VIEW;
    }

    /**
     * Checks whether the field is hidden.
     *
     * @return bool True if field is hidden.
     */
    public function isHidden(): bool
    {
        return $this === self::HIDE;
    }
}
