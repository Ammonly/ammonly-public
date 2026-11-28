<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Action\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Action\Domain\Model\ActionMetadata;

/**
 * Action Repository Interface.
 *
 * Defines contracts for querying and managing system action metadata.
 *
 * @package App\Core\Action\Domain\Repository
 */
interface ActionRepositoryInterface
{
    /**
     * Retrieves all active actions for a specific category and optional module.
     *
     * @param string   $category Action category (e.g. grid_bulk, grid_toolbar, record_row).
     * @param int|null $moduleId Optional module ID filter.
     * @return array<int, ActionMetadata> List of action metadata objects sorted by sort_order.
     */
    public function findByCategory(string $category, ?int $moduleId = null): array;

    /**
     * Finds a single action by machine name and optional module.
     *
     * @param string   $name     Action unique name.
     * @param int|null $moduleId Optional module ID filter.
     * @return ActionMetadata|null Action metadata or null if not found.
     */
    public function findByName(string $name, ?int $moduleId = null): ?ActionMetadata;
}
