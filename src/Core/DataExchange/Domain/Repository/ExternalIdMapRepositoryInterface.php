<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Vendor-neutral repository contract tracking external source IDs mapped into Ammonly tier records.
 */
interface ExternalIdMapRepositoryInterface
{
    /**
     * Ensures the `<prefix>_core_external_id_map` tables exist across active tiers.
     */
    public function ensureSchemaExists(): void;

    /**
     * Resolves an Ammonly target record ID previously mapped from an external source record.
     */
    public function findTargetId(
        string $sourceSystem,
        string $sourceEntity,
        string $sourceId,
        string $targetTier = 'workspace',
    ): ?int;

    /**
     * Loads all `source_id => target_id` mappings for a given source entity and target tier.
     *
     * @return array<string, int>
     */
    public function fetchEntityMap(
        string $sourceSystem,
        string $sourceEntity,
        string $targetTier = 'workspace',
    ): array;

    /**
     * Inserts or updates a mapping entry across canonical (`p_`) and target tier external ID map tables.
     */
    public function upsertMapping(
        string $sourceSystem,
        string $sourceEntity,
        string $sourceId,
        string $targetTier,
        string $targetModule,
        int $targetId,
        ?string $payloadHash = null,
    ): void;

    /**
     * Truncates target tables and removes external ID map entries scoped to a re-executed migration step.
     *
     * @param list<string> $sourceEntities
     * @param list<string> $targetTables
     */
    public function purgeMappingsForStep(
        string $sourceSystem,
        array $sourceEntities,
        array $targetTables = [],
    ): int;

    /**
     * Counts mapped records for reconciliation verification.
     */
    public function countMappings(
        string $sourceSystem,
        ?string $sourceEntity = null,
        string $targetTier = 'workspace',
    ): int;

    /**
     * Rebuilds global search indexes and cross-tier catalog synchronization after migration steps complete.
     *
     * @param list<string>|null $tierPrefixes
     */
    public function optimizePostMigrationIndexes(?array $tierPrefixes = null): void;
}
