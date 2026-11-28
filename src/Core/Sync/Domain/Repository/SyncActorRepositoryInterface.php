<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncActorPayloadDto;

/**
 * Interface for Sync Actors Repository.
 *
 * Manages cross-tier identity mapping for record owners, creators, and contacts.
 */
interface SyncActorRepositoryInterface
{
    /**
     * Upserts an actor record in the intermediate synchronization table.
     *
     * @param SyncActorPayloadDto $dto Actor payload DTO.
     */
    public function upsertActor(SyncActorPayloadDto $dto): void;

    /**
     * Resolves an actor by key (e.g. 'crm:user:15').
     *
     * @param string $actorKey Unique actor key.
     * @return array<string, mixed>|null Actor row or null if not found.
     */
    public function findByActorKey(string $actorKey): ?array;

    /**
     * Resolves an actor by tier, entity type, and entity ID.
     *
     * @param string $tier       Tier name.
     * @param string $entityType Entity type.
     * @param int    $entityId   Entity ID.
     * @return array<string, mixed>|null Actor row or null if not found.
     */
    public function findByEntity(string $tier, string $entityType, int $entityId): ?array;

    /**
     * Resolves actor display name by entity ID from an opposite tier.
     *
     * @param int    $entityId   Owner or user ID.
     * @param string $sourceTier Source tier ('crm' or 'helpdesk').
     * @return string|null Full display name or null.
     */
    public function resolveActorName(int $entityId, string $sourceTier): ?string;

    /**
     * Returns a map of actor options for a target tier.
     *
     * @param string $targetTier Target tier requesting options ('helpdesk' or 'crm').
     * @return list<array{id: int, label: string, is_active: int, group: string}>
     */
    public function findActorOptionsForTier(string $targetTier): array;

    /**
     * Fetches user rows for initial actor seeding when the source table exists.
     *
     * @param string       $table   Whitelisted user table name.
     * @param list<string> $columns Explicit column projection.
     * @return list<array<string, mixed>>
     */
    public function fetchSeedRowsIfTableExists(string $table, array $columns): array;
}
