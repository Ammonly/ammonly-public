<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DomainException;

/**
 * Exception thrown when attempting to delete a structure node or user without required reassignment.
 *
 * Enforces Rule 2: Deleting organizational structure nodes or users requires an explicit
 * target reassignment entity for all assigned records and child entities.
 *
 * @package App\Modules\Panel\Identity\Structure\Domain\Exception
 */
final class StructureReassignRequiredException extends DomainException
{
    /**
     * Factory method for structure node deletion with existing dependencies.
     *
     * @param int $structureId Structure node ID.
     * @param int $recordCount Number of owned records.
     * @param int $userCount Number of assigned users.
     * @param int $childNodeCount Number of child structure nodes.
     * @return self
     */
    public static function forStructure(
        int $structureId,
        int $recordCount,
        int $userCount,
        int $childNodeCount
    ): self {
        $reasons = [];
        if ($recordCount > 0) {
            $reasons[] = sprintf('%d assigned record(s)', $recordCount);
        }
        if ($userCount > 0) {
            $reasons[] = sprintf('%d assigned user(s)', $userCount);
        }
        if ($childNodeCount > 0) {
            $reasons[] = sprintf('%d subordinate structure node(s)', $childNodeCount);
        }

        return new self(
            sprintf(
                'Cannot delete structure node (ID: %d) because it has active dependencies (%s). '
                . 'You must reassign all dependencies to another target before deletion.',
                $structureId,
                implode(', ', $reasons)
            )
        );
    }

    /**
     * Factory method for user deletion with existing ownership or memberships.
     *
     * @param int $userId Target user ID.
     * @param int $recordCount Number of owned records.
     * @return self
     */
    public static function forUser(int $userId, int $recordCount): self
    {
        return new self(
            sprintf(
                'Cannot delete user (ID: %d) because user owns %d record(s). '
                . 'You must reassign record ownership before deletion.',
                $userId,
                $recordCount
            )
        );
    }
}
