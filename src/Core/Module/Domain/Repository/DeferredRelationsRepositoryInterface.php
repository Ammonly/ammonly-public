<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for deferred cross-pack module relation catalog lookup and statement execution.
 */
interface DeferredRelationsRepositoryInterface
{
    /**
     * Loads all installed module ID/name pairs for the target tier prefix, or null when catalog preload is unsupported.
     *
     * @return list<array<string, mixed>>|null
     */
    public function loadModuleCatalogRows(string $tablePrefix): ?array;

    /**
     * Resolves a single module primary key by numeric ID or machine slug.
     */
    public function findModuleId(string $tablePrefix, int|string $module): ?int;

    /**
     * Upserts a 1:M relation record for resolved source and target module IDs.
     *
     * @param array{
     *     name: string,
     *     label: string,
     *     source_module: int|string,
     *     target_module: int|string,
     *     target_field_key: string,
     *     relation_type?: string,
     *     allowed_actions?: string,
     *     sort_order?: int
     * } $data
     */
    public function upsertRelation1M(string $tablePrefix, int $sourceId, int $targetId, array $data): bool;

    /**
     * Executes a validated relation SQL statement.
     */
    public function executeStatement(string $sql): void;
}
