<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Defines module-level base access policy tiers.
 *
 * @package App\Core\Access\Domain\Model
 */
enum ModuleAccessLevel: string
{
    case PUBLIC_READ = 'public_read';
    case PUBLIC_EDIT = 'public_edit';
    case PUBLIC_DELETE = 'public_delete';
    case PRIVATE = 'private';

    /**
     * Checks if this level allows any public access.
     *
     * @return bool True if level is not strictly private.
     */
    public function isPublic(): bool
    {
        return $this !== self::PRIVATE;
    }

    /**
     * Checks if actor can view unassigned records under this level.
     *
     * @return bool True if read access is granted to all authenticated actors.
     */
    public function allowsPublicRead(): bool
    {
        return $this !== self::PRIVATE;
    }

    /**
     * Checks if actor can edit unassigned records under this level.
     *
     * @return bool True if public edit is granted.
     */
    public function allowsPublicEdit(): bool
    {
        return $this === self::PUBLIC_EDIT || $this === self::PUBLIC_DELETE;
    }

    /**
     * Checks if actor can delete unassigned records under this level.
     *
     * @return bool True if public delete is granted.
     */
    public function allowsPublicDelete(): bool
    {
        return $this === self::PUBLIC_DELETE;
    }

    /**
     * Returns human-readable label.
     *
     * @return string Label in English.
     */
    public function label(): string
    {
        return match ($this) {
            self::PUBLIC_READ => 'Public: View',
            self::PUBLIC_EDIT => 'Public: Edit',
            self::PUBLIC_DELETE => 'Public: Delete',
            self::PRIVATE => 'Private',
        };
    }

    /**
     * Returns detailed description of the access tier behavior.
     *
     * @return string Description text in English.
     */
    public function description(): string
    {
        return match ($this) {
            self::PUBLIC_READ => 'Everyone can view unassigned records, without edit/delete permissions.',
            self::PUBLIC_EDIT => 'Everyone can view and edit unassigned records, without delete permissions.',
            self::PUBLIC_DELETE => 'Everyone can view, edit and delete any records in the module.',
            self::PRIVATE => 'Access restricted to own records, structure units and defined rules.',
        };
    }
}
