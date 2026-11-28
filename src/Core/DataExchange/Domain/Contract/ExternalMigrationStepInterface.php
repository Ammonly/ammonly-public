<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Model\MigrationRunContextDto;
use App\Core\DataExchange\Domain\Model\MigrationStepResultDto;
use App\Core\DataExchange\Domain\Repository\ExternalIdMapRepositoryInterface;

/**
 * Contract for a single deterministic, idempotent step in an external data migration DAG.
 */
interface ExternalMigrationStepInterface
{
    /**
     * Unique lowercase step identifier (e.g. `dictionaries`, `users`, `companies`).
     */
    public function getStepKey(): string;

    /**
     * Human-readable step description.
     */
    public function getLabel(): string;

    /**
     * Upstream step keys that must execute before this step during `--all` runs.
     *
     * @return list<string>
     */
    public function dependsOn(): array;

    /**
     * Source entity identifiers written into `core_external_id_map` by this step.
     *
     * @return list<string>
     */
    public function getSourceEntities(): array;

    /**
     * Physical Ammonly tables populated exclusively by this step (eligible for `--truncate-target`).
     *
     * @return list<string>
     */
    public function getTargetTables(): array;

    /**
     * Executes extraction, transformation, and loading for this step.
     */
    public function execute(
        MigrationRunContextDto $context,
        ExternalIdMapRepositoryInterface $idMap,
    ): MigrationStepResultDto;
}
