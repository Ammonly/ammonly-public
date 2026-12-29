<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Domain Repository Contract for fetching geographical addresses and records for maps.
 *
 * @package App\Modules\Workspace\Desk\Maps\Domain\Repository
 */
interface MapRecordRepositoryInterface
{
    /**
     * Finds single record with address coordinates and related hierarchy records.
     *
     * @param string                 $module  Module name (companies, partners, contacts).
     * @param int                    $id      Record primary key ID.
     * @param PermissionContext|null $context Optional security context for BOLA enforcement.
     * @param object|null            $guard   Optional permission guard instance.
     * @return array{record: array<string, mixed>|null, hierarchy: array<int, array<string, mixed>>}
     */
    public function findRecordWithHierarchy(
        string $module,
        int $id,
        ?PermissionContext $context = null,
        ?object $guard = null
    ): array;

    /**
     * Fetches batch address records by IDs.
     *
     * @param string                 $module  Module name.
     * @param array<int, int>        $ids     Record IDs.
     * @param PermissionContext|null $context Optional security context for BOLA enforcement.
     * @param object|null            $guard   Optional permission guard instance.
     * @return array<int, array<string, mixed>>
     */
    public function fetchBatchRecords(
        string $module,
        array $ids,
        ?PermissionContext $context = null,
        ?object $guard = null
    ): array;

    /**
     * Fetches authentication log records with IPs by log IDs (Panel tier only).
     *
     * @param array<int, int>        $ids     Log record IDs.
     * @param PermissionContext|null $context Optional security context for tier and CBAC check.
     * @param object|null            $guard   Optional permission guard instance.
     * @return array<int, array<string, mixed>>
     */
    public function fetchAuthLogRows(
        array $ids,
        ?PermissionContext $context = null,
        ?object $guard = null
    ): array;
}
