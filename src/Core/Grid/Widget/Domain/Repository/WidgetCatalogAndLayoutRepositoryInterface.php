<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for grid widget catalog discovery, batch filter inspection, layout positions, and live refresh.
 */
interface WidgetCatalogAndLayoutRepositoryInterface
{
    /**
     * @param list<array<string, mixed>> $items
     */
    public function updateDatabasePositions(string $tablePrefix, array $items): void;

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchActiveCatalogWidgetRows(string $tablePrefix): array;

    /**
     * @return list<int>
     */
    public function fetchPlacedWidgetIdsForModule(string $tablePrefix, int $moduleId): array;

    /**
     * Returns raw filter rows for the given module IDs, or null when the filter table schema is unavailable.
     *
     * @param list<int> $moduleIds
     * @return list<array<string, mixed>>|null
     */
    public function fetchModuleFilterRowsBatch(string $tablePrefix, array $moduleIds): ?array;

    /**
     * @return array<string, mixed>|null
     */
    public function findRelationWidgetRow(string $tablePrefix, int $relationId): ?array;

    /**
     * @return array<string, mixed>|null
     */
    public function findUserLayoutPreferenceOverride(
        string $tablePrefix,
        int $actorTierId,
        int $actorUserId,
        int $relationId,
    ): ?array;
}
