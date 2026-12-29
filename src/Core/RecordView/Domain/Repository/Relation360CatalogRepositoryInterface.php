<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for 360° Record View module and relation catalog queries.
 *
 * @package App\Core\RecordView\Domain\Repository
 */
interface Relation360CatalogRepositoryInterface
{
    /**
     * Loads active module metadata rows for the given tier table prefix.
     *
     * @return list<array<string, mixed>>
     */
    public function queryActiveModuleRows(string $prefix): array;

    /**
     * Loads active `1:M` relation definitions originating from a source module.
     *
     * @return list<array<string, mixed>>
     */
    public function query1mDefinitions(string $prefix, int $sourceModuleId): array;

    /**
     * Loads active `M:M` relation definitions for the given tier table prefix.
     *
     * @return list<array<string, mixed>>
     */
    public function queryActiveMmRelationRows(string $prefix): array;

    /**
     * Executes a parameterized read query for 360° relation hydrators, returning empty array on error.
     *
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchRows(string $sql, array $params = []): array;
}
