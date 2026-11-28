<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain Repository Contract for Per-User Filter Custom Columns Persistence.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface FilterUserColumnsRepositoryInterface
{
    /**
     * Finds customized visible column keys for a specific filter and user.
     *
     * @param int $filterId Target filter primary key.
     * @param int $userId Target user primary key.
     * @return list<string>|null Ordered list of field keys if customized, or null for default.
     */
    public function findUserColumns(int $filterId, ?int $userId): ?array;

    /**
     * Persists or updates customized visible column keys for a specific filter and user.
     *
     * @param int $filterId Target filter primary key.
     * @param int $userId Target user primary key.
     * @param list<string> $columns Ordered list of field keys.
     * @param string|null $letterField Optional customized letter filter field key or 'none'.
     * @return void
     */
    public function saveUserColumns(int $filterId, int $userId, array $columns, ?string $letterField = null): void;

    /**
     * Finds customized first-letter filter field key for a specific filter and user.
     *
     * @param int $filterId Target filter primary key.
     * @param int|null $userId Target user primary key.
     * @return string|null Field key, 'none' if disabled, or null for default.
     */
    public function findUserLetterField(int $filterId, ?int $userId): ?string;

    /**
     * Resets customized columns for a filter and user by deleting the customization record.
     *
     * @param int $filterId Target filter primary key.
     * @param int|null $userId Target user primary key.
     * @return bool True if a record was removed, false if none existed.
     */
    public function resetUserColumns(int $filterId, ?int $userId): bool;

    /**
     * Checks whether user-specific custom columns exist for a filter.
     *
     * @param int $filterId Target filter primary key.
     * @param int|null $userId Target user primary key.
     * @return bool True if custom columns exist.
     */
    public function hasUserColumns(int $filterId, ?int $userId): bool;

    /**
     * Finds full persisted filter state (columns, letter_field, sort, per_page, filters) for a user.
     *
     * @param int $filterId Target filter primary key.
     * @param int|null $userId Target user primary key.
     * @return array<string, mixed>|null Persisted user filter state or null if not customized.
     */
    public function findUserFilterState(int $filterId, ?int $userId): ?array;

    /**
     * Merges and persists user filter state (sort, per_page, filters, record_status, columns, letter_field).
     *
     * @param int $filterId Target filter primary key.
     * @param int $userId Target user primary key.
     * @param array<string, mixed> $state Partial or full filter state to merge and persist.
     * @return void
     */
    public function saveUserFilterState(int $filterId, int $userId, array $state): void;
}
