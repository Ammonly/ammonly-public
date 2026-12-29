<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for module-isolated Grid and Dashboard tabs and widget-to-tab assignments.
 */
interface GridTabsRepositoryInterface
{
    public function hasTabsStorage(string $tablePrefix): bool;

    public function hasRelationTabColumn(string $tablePrefix): bool;

    /**
     * @return array<string, mixed>|null
     */
    public function findActiveGridTabById(string $tablePrefix, int $tabId): ?array;

    /**
     * @param array{
     *     module_id: int,
     *     slug: string,
     *     label: string,
     *     icon_class: string,
     *     actor_user_id: int,
     *     can_share: int
     * } $spec
     * @return array{id: int, sort_order: int, is_shared: bool}
     */
    public function insertGridTab(string $tablePrefix, array $spec): array;

    public function updateGridTab(string $tablePrefix, int $tabId, string $label, string $iconClass): void;

    public function deleteGridTabAndUnassignWidgets(string $tablePrefix, int $tabId): void;

    /**
     * @return array<string, mixed>|null
     */
    public function findRelationOwnershipRow(string $tablePrefix, int $relationId): ?array;

    public function assignRelationToTab(string $tablePrefix, int $relationId, ?int $targetTabId): void;

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchAccessibleCustomTabRows(string $tablePrefix, int $moduleId, int $actorUserId): array;

    public function countPrimaryActiveWidgets(string $tablePrefix, int $moduleId, int $actorUserId): int;
}
