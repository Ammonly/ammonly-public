<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

interface InventoryFieldRepositoryInterface
{
    /**
     * Finds all inventory fields configured for a given module.
     *
     * @param int $moduleId
     * @return array<int, array<string, mixed>>
     */
    public function findByModule(int $moduleId): array;

    /**
     * Creates a new inventory field record.
     *
     * @param array<string, mixed> $data
     * @return int
     */
    public function create(array $data): int;

    /**
     * Updates an inventory field record.
     *
     * @param int $id
     * @param array<string, mixed> $data
     * @return void
     */
    public function update(int $id, array $data): void;

    /**
     * Deletes an inventory field record.
     *
     * @param int $id
     * @return void
     */
    public function delete(int $id): void;
}
