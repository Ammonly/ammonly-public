<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for batch-loading M:M pivot badge rows (`UIType 7010` `relation_mm_badges`).
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface RelationMmBadgesQueryRepositoryInterface
{
    /**
     * Checks whether both the M:M pivot table and target entity table exist in the active schema.
     *
     * @param array<string, string> $spec
     */
    public function hasPivotAndTargetTables(array $spec): bool;

    /**
     * Fetches batch M:M pivot rows joined with target entity labels and CBAC/BOLA ownership columns.
     *
     * @param array<string, string> $spec
     * @param list<int>             $sourceIds
     * @return list<array<string, mixed>>
     */
    public function fetchBatchPivotRows(array $spec, array $sourceIds): array;
}
