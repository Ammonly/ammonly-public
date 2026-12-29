<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for provisioning tier-scoped navigation menu groups and module entries.
 */
interface ModuleMenuRegistrationRepositoryInterface
{
    public function menuTableExists(string $table): bool;

    public function findExistingMenuItemId(string $table, string $moduleName, string $routeUrl): ?int;

    /**
     * @return array<string, mixed>|null
     */
    public function findMenuItemById(string $table, int $existingId): ?array;

    /**
     * @param array{
     *     parent_id: int|null,
     *     label: string,
     *     icon_class: string,
     *     sort_order: int,
     *     app_profile: string,
     *     module_name: string
     * } $data
     */
    public function updateMenuItem(string $table, int $existingId, array $data): void;

    /**
     * @param array{
     *     parent_id: int|null,
     *     label: string,
     *     route_url: string,
     *     icon_class: string,
     *     sort_order: int,
     *     app_profile: string,
     *     module_name: string,
     *     target_tier_id: int,
     *     user_id: int
     * } $data
     */
    public function insertMenuItem(string $table, array $data): void;

    /**
     * @param array{
     *     parent_key: string,
     *     parent_label: string,
     *     parent_icon: string,
     *     parent_sort: int,
     *     app_profile: string,
     *     target_tier_id: int,
     *     user_id: int
     * } $groupSpec
     */
    public function findOrInsertParentMenuGroup(string $table, array $groupSpec): int;
}
