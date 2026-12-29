<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Administrator\Application\Query;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Identity\Administrator\Domain\Repository\AdministratorRepositoryInterface;

/**
 * Administrator List Query Handler.
 *
 * Reads all platform administrator accounts for DataGrid display in the admin console
 * while stripping credential hashes from outbound list rows.
 *
 * @package App\Modules\Panel\Identity\Administrator\Application\Query
 */
final readonly class ListAdministratorsHandler
{
    public function __construct(
        private AdministratorRepositoryInterface $repository,
    ) {
    }

    /**
     * Executes query and returns sanitized paginated administrator list.
     *
     * @param int $limit  Maximum records to return.
     * @param int $offset Pagination offset.
     * @return array{items: list<array<string, mixed>>, total: int} Paginated results.
     */
    public function handle(int $limit = 50, int $offset = 0): array
    {
        $result = $this->repository->findPaginated($limit, $offset);
        $sanitized = [];
        foreach ($result['items'] as $row) {
            unset($row['password_hash']);
            $sanitized[] = $row;
        }

        return [
            'items' => $sanitized,
            'total' => $result['total'],
        ];
    }
}
