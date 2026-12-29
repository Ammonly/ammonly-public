<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Menu Management Application Service Contract.
 *
 * Provides CRUD, tree assembly, reordering, and tier-specific navigation operations.
 *
 * @package App\Modules\Panel\System\Menu\Application\Service
 */
interface MenuManagementServiceInterface
{
    /**
     * Retrieves structured tree and sections representation for management panel.
     *
     * @param int $targetTierId Target tier identifier (1=Panel, 2=Helpdesk, 3=CRM, 4=Shop).
     * @return array<string, mixed> Structured management payload with sections, items, and stats.
     */
    public function getManageTree(int $targetTierId): array;

    /**
     * Creates a new menu item or section.
     *
     * @param array<string, mixed>   $data    Item creation parameters.
     * @param PermissionContext|null $context Optional actor permission context.
     * @return array<string, mixed> Newly created menu item record.
     */
    public function createItem(array $data, ?PermissionContext $context = null): array;

    /**
     * Updates an existing menu item or section.
     *
     * @param int                    $id      Target item identifier.
     * @param array<string, mixed>   $data    Item update parameters.
     * @param PermissionContext|null $context Optional actor permission context.
     * @return array<string, mixed> Updated menu item record.
     */
    public function updateItem(int $id, array $data, ?PermissionContext $context = null): array;

    /**
     * Deletes a menu item or section.
     *
     * @param int                    $id      Target item identifier.
     * @param PermissionContext|null $context Optional actor permission context.
     * @return bool True if deleted successfully.
     */
    public function deleteItem(int $id, ?PermissionContext $context = null): bool;

    /**
     * Reorders multiple items with updated parent IDs and sort orders.
     *
     * @param list<array{id: int, parent_id: int|null, sort_order: int}> $items   Reorder specifications.
     * @param PermissionContext|null                                     $context Optional actor context.
     * @return bool True if batch reorder succeeded.
     */
    public function reorder(array $items, ?PermissionContext $context = null): bool;

    /**
     * Moves a single item up or down relative to its siblings.
     *
     * @param int                    $id        Target item identifier.
     * @param string                 $direction Movement direction ('up' or 'down').
     * @param PermissionContext|null $context   Optional actor permission context.
     * @return array<string, mixed> Updated item state.
     */
    public function move(int $id, string $direction, ?PermissionContext $context = null): array;
}
