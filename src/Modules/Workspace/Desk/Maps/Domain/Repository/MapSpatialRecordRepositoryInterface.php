<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure Domain persistence contract for spatial bounding-box, hierarchy, and auth-log point queries.
 */
interface MapSpatialRecordRepositoryInterface
{
    public function isAvailable(): bool;

    /**
     * @param array{inner: string, sub: string} $ownerCols
     * @param array<string, mixed>              $params
     * @return list<array<string, mixed>>
     */
    public function fetchNearbyCandidateRows(
        string $table,
        bool $isPerson,
        bool $hasSpecialAccess,
        array $ownerCols,
        string $scopeSql,
        array $params,
        int $limit,
    ): array;

    /**
     * @param array{inner: string, sub: string} $ownerCols
     * @param array<string, mixed>              $params
     * @return array<string, mixed>|null
     */
    public function fetchHierarchyRootRow(
        string $table,
        bool $hasSpecialAccess,
        array $ownerCols,
        string $scopeSql,
        array $params,
    ): ?array;

    /**
     * @param array{inner: string, sub: string} $ownerCols
     * @param array<string, mixed>              $params
     * @return list<array<string, mixed>>
     */
    public function fetchHierarchyMemberRows(
        string $table,
        bool $isPerson,
        bool $hasSpecialAccess,
        array $ownerCols,
        string $scopeSql,
        array $params,
    ): array;

    /**
     * @param array<int, int> $ids
     * @return list<array<string, mixed>>
     */
    public function fetchAuthLogRows(string $authLogTable, array $ids): array;

    /**
     * @param array{inner: string, sub: string} $ownerCols
     * @param array<int, int>                   $ids
     * @param array<string, mixed>              $params
     * @return list<array<string, mixed>>
     */
    public function fetchStandardModuleRows(
        string $table,
        bool $isPerson,
        bool $hasSpecialAccess,
        array $ownerCols,
        string $scopeSql,
        array $ids,
        array $params,
    ): array;
}
