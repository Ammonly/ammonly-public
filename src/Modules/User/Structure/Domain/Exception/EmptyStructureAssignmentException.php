<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Structure\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DomainException;

/**
 * Exception thrown when assigning a record to a structure node that has no active users.
 *
 * Enforces Rule 1: It is strictly prohibited to assign records as owner or co-owner
 * to an organizational unit that does not have at least one user assigned.
 *
 * @package App\Modules\Structure\Domain\Exception
 */
final class EmptyStructureAssignmentException extends DomainException
{
    /**
     * Factory method for empty structure node assignment attempt.
     *
     * @param int $structureId Structure node ID.
     * @param string|null $structureName Structure node name if known.
     * @return self
     */
    public static function forNode(int $structureId, ?string $structureName = null): self
    {
        $label = $structureName !== null
            ? sprintf('"%s" (ID: %d)', $structureName, $structureId)
            : sprintf('ID %d', $structureId);

        return new self(
            sprintf(
                'Cannot assign ownership to structure node %s because it has no assigned users. '
                . 'Assign at least one user to this organizational unit first.',
                $label
            )
        );
    }
}
