<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure domain contract for record security row projections and exclusive-default flag synchronization.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface EngineRecordSecurityAndDefaultRepositoryInterface
{
    /**
     * Ensures MySQL/MariaDB `group_concat_max_len` session capacity is raised for co-owner snapshot projections.
     */
    public function ensureGroupConcatMaxBytes(int $maxBytes): void;

    /**
     * Fetches a single record security projection row by primary key.
     *
     * @param list<string> $selectExpressions
     * @return array<string, mixed>|null
     */
    public function fetchSecurityRow(
        string $tableName,
        string $primaryKey,
        array $selectExpressions,
        int $recordId,
    ): ?array;

    /**
     * Fetches security projection rows for multiple record IDs in chunked `IN (...)` statements.
     *
     * @param list<string> $selectExpressions
     * @param list<int>    $recordIds
     * @return array<int, array<string, mixed>>
     */
    public function fetchSecurityRowBatch(
        string $tableName,
        string $primaryKey,
        array $selectExpressions,
        array $recordIds,
        int $chunkSize = 200,
    ): array;

    /**
     * Counts competing active `is_default = 1` records excluding `$excludeId`.
     *
     * @param array<string, string> $typeParams
     */
    public function countOtherDefaults(
        string $tableName,
        string $primaryKey,
        int $excludeId,
        string $activeClause,
        string $typeCondition,
        array $typeParams,
    ): int;

    /**
     * Clears competing flag values (`is_default` or `is_storefront_default`) for rows other than `$keepId`.
     *
     * @param array<string, string> $typeParams
     */
    public function clearOtherFlagValues(
        string $tableName,
        string $primaryKey,
        int $keepId,
        string $flagColumn,
        string $typeCondition,
        array $typeParams,
    ): void;

    /**
     * Promotes the earliest active replacement candidate to `is_default = 1` inside the active transaction.
     *
     * @param array<string, string> $typeParams
     */
    public function promoteReplacementDefaultCandidate(
        string $tableName,
        string $primaryKey,
        string $activeClause,
        string $typeCondition,
        array $typeParams,
    ): void;
}
