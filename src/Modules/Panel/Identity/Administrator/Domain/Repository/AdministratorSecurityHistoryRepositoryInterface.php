<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Administrator\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain Repository Interface for Administrator Security History & Audit Logs.
 *
 * Provides contracts for querying authentication attempts, password modifications,
 * password reset requests, and spatial login locations.
 *
 * @package App\Modules\Panel\Identity\Administrator\Domain\Repository
 */
interface AdministratorSecurityHistoryRepositoryInterface
{
    /**
     * Retrieves paginated authentication history logs for the given administrator.
     *
     * @param int      $adminId  Administrator primary key.
     * @param string   $username Administrator username.
     * @param int      $limit    Maximum records to return.
     * @param int      $offset   Pagination offset.
     * @param int|null $status   Optional status filter (1 = success, 0 = failure).
     * @return array{
     *     items: list<array<string, mixed>>,
     *     total: int
     * } Paginated authentication log entries with total count.
     */
    public function findAuthHistory(
        int $adminId,
        string $username,
        int $limit = 20,
        int $offset = 0,
        ?int $status = null
    ): array;

    /**
     * Retrieves paginated password change audit logs for the given administrator.
     *
     * @param int $adminId Administrator primary key.
     * @param int $limit   Maximum records to return.
     * @param int $offset  Pagination offset.
     * @return array{
     *     items: list<array<string, mixed>>,
     *     total: int
     * } Paginated password change audit entries with total count.
     */
    public function findPasswordChangeHistory(
        int $adminId,
        int $limit = 20,
        int $offset = 0
    ): array;

    /**
     * Retrieves paginated password reset requests for the given administrator.
     *
     * @param int $adminId Administrator primary key.
     * @param int $limit   Maximum records to return.
     * @param int $offset  Pagination offset.
     * @return array{
     *     items: list<array<string, mixed>>,
     *     total: int
     * } Paginated password reset entries with total count.
     */
    public function findPasswordResetHistory(
        int $adminId,
        int $limit = 20,
        int $offset = 0
    ): array;

    /**
     * Retrieves aggregated login locations with geographic coordinates and login statistics.
     *
     * @param int    $adminId  Administrator primary key.
     * @param string $username Administrator username.
     * @return list<array<string, mixed>> Aggregated login locations with latitude, longitude, and counts.
     */
    public function findLoginLocations(int $adminId, string $username): array;
}
