<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;

/**
 * Synchronization Identity Map Repository Contract.
 *
 * Manages translation and cross-tier correlation of IDs between CRM and Helpdesk.
 *
 * @package App\Core\Sync\Domain\Repository
 */
interface SyncIdentityMapRepositoryInterface
{
    /**
     * Resolves target record ID given source tier and source record ID.
     *
     * @param string $sourceTier
     * @param string $sourceModule
     * @param int    $sourceRecordId
     * @param string $targetTier
     * @param string $targetModule
     * @return int|null Target record ID if already synced, null otherwise.
     */
    public function resolveTargetId(
        string $sourceTier,
        string $sourceModule,
        int    $sourceRecordId,
        string $targetTier,
        string $targetModule
    ): ?int;

    /**
     * Finds full mapping record including version hashes.
     *
     * @return array<string, mixed>|null
     */
    public function findMapping(
        string $sourceTier,
        string $sourceModule,
        int    $sourceRecordId,
        string $targetTier,
        string $targetModule
    ): ?array;

    /**
     * Associates and records mapping pair between source and target records.
     *
     * @param SyncIdentityMapPayloadDto $dto Mapping payload DTO.
     * @return void
     */
    public function recordMapping(SyncIdentityMapPayloadDto $dto): void;

    /**
     * Removes mapping correlation upon record deletion.
     *
     * @param string $sourceTier
     * @param string $sourceModule
     * @param int    $sourceRecordId
     * @return void
     */
    public function removeMapping(string $sourceTier, string $sourceModule, int $sourceRecordId): void;
}
