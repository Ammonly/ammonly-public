<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Administrator\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for Administrator Security History & Auditing Service.
 *
 * @package App\Modules\Panel\Identity\Administrator\Application\Service
 */
interface AdministratorSecurityHistoryServiceInterface
{
    /**
     * @param int      $adminId Administrator record ID.
     * @param int      $limit   Records per page.
     * @param int      $offset  Query offset.
     * @param int|null $status  Optional status filter.
     * @return array{items: list<array<string, mixed>>, total: int, admin_username: string}
     */
    public function getAuthHistory(
        int $adminId,
        int $limit = 20,
        int $offset = 0,
        ?int $status = null
    ): array;

    /**
     * @param int $adminId Administrator record ID.
     * @param int $limit   Records per page.
     * @param int $offset  Query offset.
     * @return array{items: list<array<string, mixed>>, total: int, admin_username: string}
     */
    public function getPasswordChanges(
        int $adminId,
        int $limit = 20,
        int $offset = 0
    ): array;

    /**
     * @param int $adminId Administrator record ID.
     * @param int $limit   Records per page.
     * @param int $offset  Query offset.
     * @return array{items: list<array<string, mixed>>, total: int, admin_username: string}
     */
    public function getPasswordResets(
        int $adminId,
        int $limit = 20,
        int $offset = 0
    ): array;

    /**
     * @param int $adminId Administrator record ID.
     * @return array{items: list<array<string, mixed>>, total: int, admin_username: string}
     */
    public function getLoginLocations(int $adminId): array;

    /**
     * Resolves target administrator record metadata for `PermissionGuard::canRecord` BOLA checks.
     *
     * @return array<string, mixed>|null
     */
    public function resolveTargetRecord(int $adminId): ?array;
}
