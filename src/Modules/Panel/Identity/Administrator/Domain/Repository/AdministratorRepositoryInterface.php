<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Administrator\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Identity\Administrator\Domain\Model\Administrator;

/**
 * Domain Repository Interface for Platform Administrators.
 *
 * @package App\Modules\Panel\Identity\Administrator\Domain\Repository
 */
interface AdministratorRepositoryInterface
{
    /**
     * Finds an administrator by unique database identifier.
     *
     * @param int $id Administrator record ID.
     * @return Administrator|null Found entity or null.
     */
    public function findById(int $id): ?Administrator;

    /**
     * Finds an administrator by unique username.
     *
     * @param string $username Unique username.
     * @return Administrator|null Found entity or null.
     */
    public function findByUsername(string $username): ?Administrator;

    /**
     * Finds an administrator by unique email address.
     *
     * @param string $email Unique email.
     * @return Administrator|null Found entity or null.
     */
    public function findByEmail(string $email): ?Administrator;

    /**
     * Saves or updates an administrator entity in storage.
     *
     * @param Administrator $admin Administrator entity.
     * @return int Stored administrator ID.
     */
    public function save(Administrator $admin): int;

    /**
     * Returns paginated list of administrators for DataGrid.
     *
     * @param int $limit  Maximum records per page.
     * @param int $offset Pagination offset.
     * @return array{
     *     items: list<array<string, mixed>>,
     *     total: int
     * } Paginated results with total count.
     */
    public function findPaginated(int $limit = 50, int $offset = 0): array;
}
