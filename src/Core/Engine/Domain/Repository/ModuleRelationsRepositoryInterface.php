<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain Repository Contract for Module Relations, Filters and Picklists management.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface ModuleRelationsRepositoryInterface
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function listFilters(int $moduleId): array;

    /**
     * @return array{id: int|string, is_system: int|bool}|null
     */
    public function findFilter(int $moduleId, int $filterId): ?array;

    public function deleteFilter(int $moduleId, int $filterId): bool;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function availableFilters(int $moduleId): array;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function availablePicklists(int $moduleId): array;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listPicklists(int $moduleId): array;

    /**
     * @return array{id: int|string, is_system: int|bool}|null
     */
    public function findPicklist(int $moduleId, int $picklistId): ?array;

    public function deletePicklist(int $moduleId, int $picklistId): bool;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listGridRelations(?int $moduleId = null, ?int $widgetId = null): array;

    /**
     * @return array{id: int|string, module_id: int|string}|null
     */
    public function findGridRelation(int $relationId): ?array;

    public function deleteGridRelation(int $relationId): bool;
}
