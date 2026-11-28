<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;

/**
 * Persistence contract for module metadata lookup and parent/child synchronization topology queries.
 *
 * @package App\Core\Sync\Domain\Repository
 */
interface SyncTopologyRepositoryInterface
{
    /**
     * Resolves module ID and physical table name from `p_core_module_records` when available.
     *
     * @return array{module_id: int|null, table_name: string|null}|null
     */
    public function findModuleMetadata(string $tier, string $moduleName): ?array;

    /**
     * Fetches child record mappings linked to a parent record in `p_core_sync_identity_map`.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchChildMappings(string $tier, string $moduleName, int $recordId): array;

    /**
     * Updates extended topology columns on `p_core_sync_identity_map` when present in schema.
     */
    public function enrichExtendedMappingColumns(SyncIdentityMapPayloadDto $dto): void;
}
