<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Server\About\Domain\Model\SystemRequirement;

/**
 * System Requirements Repository Interface.
 *
 * @package App\Modules\Panel\Server\About\Domain\Repository
 */
interface SystemRequirementsRepositoryInterface
{
    /**
     * Retrieves all active system requirements, optionally filtered by category.
     *
     * @param string|null $category Optional category filter.
     * @return array<int, SystemRequirement> List of active system requirements.
     */
    public function getActiveRequirements(?string $category = null): array;

    /**
     * Finds a single system requirement by its unique key.
     *
     * @param string $key Unique requirement key.
     * @return SystemRequirement|null Found requirement or null.
     */
    public function getRequirementByKey(string $key): ?SystemRequirement;
}
