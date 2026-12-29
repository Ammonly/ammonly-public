<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Projects\Projects\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Projects\Projects\Domain\Model\ProjectStage;
use App\Modules\Workspace\Projects\Projects\Domain\Model\ProjectTask;

/**
 * Pure Domain persistence contract for cascading Project & Stage progress rollups.
 */
interface ProjectProgressRollupRepositoryInterface
{
    /** @return array{stage_id: ?int, project_id: ?int}|null */
    public function findTaskParentIds(int $taskId): ?array;

    /** @return array<int, ProjectTask> */
    public function loadStageTasks(int $stageId): array;

    /** @return array<int, ProjectStage> */
    public function loadProjectStages(int $projectId): array;

    /** @return array<int, ProjectTask> */
    public function loadProjectTasks(int $projectId): array;

    public function updateStageMetrics(int $stageId, float $progress, float $actualHours): void;

    public function updateProjectMetrics(int $projectId, float $progress, float $actualHours): void;
}
