<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

interface DataMappingRepositoryInterface
{
    /**
     * Finds mapping rules by source and target modules.
     *
     * @param int $sourceModuleId
     * @param int $targetModuleId
     * @return array<string, mixed>|null
     */
    public function findMapping(int $sourceModuleId, int $targetModuleId): ?array;

    /**
     * Finds all mapping configurations.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findAll(): array;

    /**
     * Saves mapping configuration.
     *
     * @param array<string, mixed> $data
     * @return int
     */
    public function save(array $data): int;
}
