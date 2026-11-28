<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Interface for ensuring physical database columns exist for module field definitions.
 */
interface PhysicalFieldColumnSynchronizerInterface
{
    /**
     * Ensures physical column exists in the module database table.
     *
     * @param int $moduleId Target module ID.
     * @param string $fieldKey Field machine key / column name.
     * @param int $uitypeId Field UiType ID.
     * @param string|null $defaultValue Optional default value.
     * @return bool True if column exists or was successfully created.
     */
    public function ensureColumnExists(
        int $moduleId,
        string $fieldKey,
        int $uitypeId,
        ?string $defaultValue = null
    ): bool;

    /**
     * Synchronizes physical column definition from field payload.
     *
     * @param array<string, mixed> $fieldData Field metadata payload.
     * @return bool True if column was created or already existed.
     */
    public function synchronizeColumn(array $fieldData): bool;
}
