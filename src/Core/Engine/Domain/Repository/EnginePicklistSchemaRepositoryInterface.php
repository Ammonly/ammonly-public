<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure domain contract for inline dictionary picklist creation and value persistence helpers.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface EnginePicklistSchemaRepositoryInterface
{
    /**
     * Resolves a unique picklist machine name within `$moduleId` starting from `$baseName`.
     */
    public function resolveUniquePicklistName(int $moduleId, string $baseName): string;

    /**
     * Inserts a custom picklist header row and returns its generated ID.
     */
    public function insertInlinePicklistHeader(
        int $moduleId,
        string $name,
        string $label,
        int $actorUserId,
    ): int;

    /**
     * Inserts normalized picklist value rows for `$picklistId`.
     *
     * @param list<array{
     *     code: string,
     *     label: string,
     *     color: ?string,
     *     icon_class: ?string,
     *     sort_order: int,
     *     is_default: int
     * }> $preparedItems
     */
    public function insertInlinePicklistValues(int $picklistId, array $preparedItems, int $actorUserId): void;

    /**
     * Checks whether `$value` already exists in `$picklistId` (excluding `$excludeId` when set).
     */
    public function picklistValueCodeExists(int $picklistId, string $value, ?int $excludeId = null): bool;

    /**
     * Clears `is_default = 0` on all values belonging to `$picklistId`.
     */
    public function resetDefaultPicklistValues(int $picklistId): void;

    /**
     * Resolves `COALESCE(MAX(sort_order), 0) + 10` for `$picklistId`.
     */
    public function fetchNextPicklistSortOrder(int $picklistId): int;

    /**
     * Checks whether `$picklistId` is marked `is_system = 1`.
     */
    public function isSystemPicklist(int $picklistId): bool;
}
