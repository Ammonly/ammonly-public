<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for runtime grid widget placement creation, hiding, restoration, deletion, and hidden listings.
 */
interface WidgetPlacementRepositoryInterface
{
    /**
     * @return array<string, mixed>|null
     */
    public function findActiveCatalogWidgetById(int $catalogWidgetId): ?array;

    /**
     * @param array<string, mixed> $def
     */
    public function insertCustomWidgetRecord(array $def, int $width, int $height, int $userId): int;

    /**
     * @param array{pos_y: int, width: int, height: int} $placement
     * @param array<string, mixed> $def
     */
    public function insertRelationGridRecord(
        string $uniqueName,
        int $moduleId,
        int $widgetId,
        array $placement,
        array $def,
        int $userId,
        ?int $tabId = null,
    ): int;

    public function resolveNextGridstackY(int $moduleId): int;

    /**
     * @return array<string, mixed>|null
     */
    public function findPlacementOwnershipRow(int $relationId): ?array;

    public function deletePlacementAndCustomWidget(int $relationId, int $widgetId): void;

    public function hidePlacement(int $relationId): void;

    /**
     * @return array<string, mixed>|null
     */
    public function findRestorablePlacementRow(int $relationId): ?array;

    public function activateRestoredPlacement(int $relationId, int $nextY): void;

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchHiddenWidgetRows(int $moduleId, int $actorUserId, bool $canViewAll): array;
}
