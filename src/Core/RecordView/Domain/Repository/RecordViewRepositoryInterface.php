<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\RecordView\Domain\Model\RecordViewDefinition;

/**
 * Repository contract for single-record view metadata and persisted per-module user view preferences.
 *
 * @package App\Core\RecordView\Domain\Repository
 */
interface RecordViewRepositoryInterface
{
    /**
     * Returns active record view definitions ordered by `sort_order ASC, id ASC`.
     *
     * @return list<RecordViewDefinition>
     */
    public function findActiveForModule(string $moduleName, ?string $tablePrefix = null): array;

    /**
     * Checks whether any record view rows (active or disabled) exist in storage for `$moduleName`.
     */
    public function hasAnyDefinitionsForModule(string $moduleName, ?string $tablePrefix = null): bool;

    /**
     * Reads the persisted user-selected record view slug for `$moduleName`, or null if unset.
     */
    public function readUserPreferredView(int $userId, string $moduleName, ?string $tablePrefix = null): ?string;

    /**
     * Persists the user-selected record view slug for `$moduleName`.
     */
    public function saveUserPreferredView(
        int $userId,
        string $moduleName,
        string $viewSlug,
        ?string $tablePrefix = null,
    ): void;
}
