<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Process\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Process\Domain\Model\ModuleProcessConfig;
use App\Core\Process\Domain\Model\StageOptionMetadata;

/**
 * Repository contract for querying module process roles, dictionary stage metadata, and checklist completion weights.
 *
 * @package App\Core\Process\Domain\Repository
 */
interface ProcessMetadataRepositoryInterface
{
    /**
     * Resolves declarative process field roles for a module, or null when unconfigured.
     */
    public function findModuleProcessConfig(string $moduleName, ?string $tablePrefix = null): ?ModuleProcessConfig;

    /**
     * Returns ordered dictionary stage options keyed by `value` for the given module and stage field.
     *
     * @return array<string, StageOptionMetadata>
     */
    public function findStageOptions(string $moduleName, string $stageField, ?string $tablePrefix = null): array;

    /**
     * Returns active dictionary options for a picklist ID (e.g., `requires_reason_picklist_id`).
     *
     * @return list<array{value: string, label: string}>
     */
    public function findPicklistOptionsById(int $picklistId, ?string $tablePrefix = null): array;

    /**
     * Computes `0..100` weighted completion percentage from active Checklist items for a record,
     * or returns `null` when no active Checklist items exist for the module.
     */
    public function computeChecklistWeightedCompletion(
        string $moduleName,
        int $recordId,
        ?string $tablePrefix = null,
    ): ?int;
}
