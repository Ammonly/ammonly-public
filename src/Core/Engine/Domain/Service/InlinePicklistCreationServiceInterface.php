<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for creating inline picklist dictionaries and items.
 */
interface InlinePicklistCreationServiceInterface
{
    /**
     * Creates a new picklist dictionary and persists its values.
     *
     * @param int $moduleId Target module ID.
     * @param string $fieldLabel Label of the field.
     * @param string $fieldKey Field machine key.
     * @param string|null $customPicklistName Optional custom picklist name.
     * @param string|array<int, string> $rawValues Raw values list or delimited string.
     * @param int $actorUserId Creating user ID.
     * @return int ID of the newly created picklist header.
     */
    public function createInlinePicklist(
        int $moduleId,
        string $fieldLabel,
        string $fieldKey,
        ?string $customPicklistName,
        string|array $rawValues,
        int $actorUserId
    ): int;
}
