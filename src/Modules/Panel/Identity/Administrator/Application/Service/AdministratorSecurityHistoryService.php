<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Administrator\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Modules\Panel\Identity\Administrator\Domain\Repository\AdministratorRepositoryInterface;
use App\Modules\Panel\Identity\Administrator\Domain\Repository\AdministratorSecurityHistoryRepositoryInterface;
use App\Modules\Panel\Identity\Administrator\Domain\Model\Administrator;

/**
 * Application Service for Administrator Security History & Auditing.
 *
 * Coordinates administrator lookups and delegates query execution to
 * AdministratorSecurityHistoryRepositoryInterface adhering strictly to DDD and SRP.
 *
 * @package App\Modules\Panel\Identity\Administrator\Application\Service
 */
final readonly class AdministratorSecurityHistoryService implements
    AdministratorSecurityHistoryServiceInterface
{
    public function __construct(
        private AdministratorRepositoryInterface $adminRepository,
        private AdministratorSecurityHistoryRepositoryInterface $historyRepository,
    ) {
    }

    /**
     * Returns paginated authentication history logs for an administrator.
     *
     * @param int      $adminId Administrator record ID.
     * @param int      $limit   Records per page.
     * @param int      $offset  Query offset.
     * @param int|null $status  Optional status filter (1 = success, 0 = failure).
     * @return array{items: list<array<string, mixed>>, total: int, admin_username: string}
     * @throws RecordNotFoundException When administrator does not exist.
     */
    public function getAuthHistory(
        int $adminId,
        int $limit = 20,
        int $offset = 0,
        ?int $status = null
    ): array {
        $admin = $this->assertAdminExists($adminId);
        $result = $this->historyRepository->findAuthHistory(
            adminId: $adminId,
            username: $admin->getUsername(),
            limit: $limit,
            offset: $offset,
            status: $status
        );

        return [
            'items'          => $result['items'],
            'total'          => $result['total'],
            'admin_username' => $admin->getUsername(),
        ];
    }

    /**
     * Returns paginated password change audit logs for an administrator.
     *
     * @param int $adminId Administrator record ID.
     * @param int $limit   Records per page.
     * @param int $offset  Query offset.
     * @return array{items: list<array<string, mixed>>, total: int, admin_username: string}
     * @throws RecordNotFoundException When administrator does not exist.
     */
    public function getPasswordChanges(
        int $adminId,
        int $limit = 20,
        int $offset = 0
    ): array {
        $admin = $this->assertAdminExists($adminId);
        $result = $this->historyRepository->findPasswordChangeHistory(
            adminId: $adminId,
            limit: $limit,
            offset: $offset
        );

        return [
            'items'          => $result['items'],
            'total'          => $result['total'],
            'admin_username' => $admin->getUsername(),
        ];
    }

    /**
     * Returns paginated password reset records for an administrator.
     *
     * @param int $adminId Administrator record ID.
     * @param int $limit   Records per page.
     * @param int $offset  Query offset.
     * @return array{items: list<array<string, mixed>>, total: int, admin_username: string}
     * @throws RecordNotFoundException When administrator does not exist.
     */
    public function getPasswordResets(
        int $adminId,
        int $limit = 20,
        int $offset = 0
    ): array {
        $admin = $this->assertAdminExists($adminId);
        $result = $this->historyRepository->findPasswordResetHistory(
            adminId: $adminId,
            limit: $limit,
            offset: $offset
        );

        return [
            'items'          => $result['items'],
            'total'          => $result['total'],
            'admin_username' => $admin->getUsername(),
        ];
    }

    /**
     * Returns aggregated login locations and GPS points for an administrator.
     *
     * @param int $adminId Administrator record ID.
     * @return array{items: list<array<string, mixed>>, total: int, admin_username: string}
     * @throws RecordNotFoundException When administrator does not exist.
     */
    public function getLoginLocations(int $adminId): array
    {
        $admin = $this->assertAdminExists($adminId);
        $locations = $this->historyRepository->findLoginLocations(
            adminId: $adminId,
            username: $admin->getUsername()
        );

        return [
            'items'          => $locations,
            'total'          => count($locations),
            'admin_username' => $admin->getUsername(),
        ];
    }

    /** {@inheritdoc} */
    public function resolveTargetRecord(int $adminId): ?array
    {
        $admin = $this->adminRepository->findById($adminId);
        if ($admin === null) {
            return null;
        }

        return [
            'id'             => $admin->getId(),
            'module_name'    => 'system_users',
            'owner'          => $admin->getOwner(),
            'created_by'     => $admin->getCreatedBy(),
            'special_access' => $admin->getSpecialAccess(),
        ];
    }

    /**
     * Asserts that administrator exists or throws RecordNotFoundException.
     *
     * @param int $adminId Administrator record ID.
     * @return \App\Modules\Panel\Identity\Administrator\Domain\Model\Administrator
     * @throws RecordNotFoundException
     */
    private function assertAdminExists(int $adminId): Administrator
    {
        $admin = $this->adminRepository->findById($adminId);
        if ($admin === null) {
            throw new RecordNotFoundException("Administrator with ID {$adminId} not found.");
        }

        return $admin;
    }
}
