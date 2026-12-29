<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain query and persistence contract for Calendar events, user directory counters,
 * picklist facets, and scoped temporal projections.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface EngineCalendarQueryRepositoryInterface
{
    /**
     * Resolves distinct peer user IDs sharing organizational structures with the actor.
     *
     * @return list<int>
     */
    public function findTeamMemberUserIds(string $prefix, int $actorUserId): array;

    /**
     * Fetches active `calendar_event_type` and `calendar_status` picklist rows from Panel catalog.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchActiveCalendarFacetRows(): array;

    /**
     * Fetches paginated user directory rows ordered by pinned priority, active status, and username.
     *
     * @param list<string>                     $userCols
     * @param array<string, mixed>             $userParams
     * @param list<int>                        $pinnedIds
     * @param array{limit: int, offset: int}   $window
     * @return list<array<string, mixed>>
     */
    public function fetchUserDirectoryPageRows(
        string $userTable,
        array $userCols,
        string $userWhere,
        array $userParams,
        array $pinnedIds,
        array $window,
    ): array;

    /**
     * Fetches bounded event counts grouped by `owner` for the active page of user IDs.
     *
     * @param list<int>                                 $userIds
     * @param array<string, mixed>                      $filterParams
     * @param array{start: string|null, end: string|null} $dateRange
     * @return array<int, int>
     */
    public function fetchBoundedUserEventCounts(
        string $tableName,
        string $tableAlias,
        array $userIds,
        string $filterWhere,
        array $filterParams,
        array $dateRange,
    ): array;

    /**
     * Resolves declared temporal `field_key` identifiers for a module, or `null` when catalog metadata is absent.
     *
     * @param list<int> $temporalUiTypeIds
     * @return list<string>|null
     */
    public function findDeclaredTemporalFieldKeys(
        string $activePrefix,
        int $moduleId,
        array $temporalUiTypeIds,
    ): ?array;

    /**
     * Probes active module table, route, decoded calendar config, and primary title field in the given tier prefix.
     *
     * @return array<string, mixed>|null
     */
    public function probeActiveModuleCalendarMetadata(string $prefix, string $moduleName): ?array;

    /**
     * Executes a scoped temporal projection query against a target module table.
     *
     * @param list<string>         $whereClauses
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function queryProjectedCalendarRows(
        string $table,
        string $colSql,
        array $whereClauses,
        array $params,
        string $startCol,
        int $limit,
    ): array;

    /**
     * Executes primary module calendar event range query.
     *
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function queryModuleCalendarEventRows(
        string $tableName,
        string $tableAlias,
        string $selectCols,
        string $whereSql,
        array $params,
        string $startCol,
        int $limit,
    ): array;

    /**
     * Executes related calendar event lookup joined with tier users table.
     *
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function queryRelatedCalendarEventRows(
        string $calTable,
        string $usersTable,
        string $whereClause,
        array $params,
        int $limit,
    ): array;

    /**
     * Fetches an active calendar event row by ID for status mutation verification.
     *
     * @param list<string> $cols
     * @return array<string, mixed>|null
     */
    public function findActiveCalendarEventById(string $table, array $cols, int $parentId): ?array;

    /**
     * Updates the `status` column of an active calendar event record.
     *
     * @param list<string> $cols
     */
    public function updateCalendarEventStatus(string $table, array $cols, int $parentId, string $status): void;
}
