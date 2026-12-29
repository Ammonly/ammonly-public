<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Projects\Projects\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Contract\KanbanCascadeRollupInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Projects\Projects\Domain\Repository\ProjectProgressRollupRepositoryInterface;
use App\Modules\Workspace\Projects\Projects\Infrastructure\Repository\SqlProjectProgressRollupRepository;
use PDO;

/**
 * Cascading progress rollup handler for Project Tasks Kanban card transitions.
 *
 * Recalculates stage and project percentage progress and actual hours when a task card moves.
 *
 * @package App\Modules\Workspace\Projects\Projects\Application\Service
 */
final readonly class ProjectTaskKanbanRollupService implements KanbanCascadeRollupInterface
{
    private const string TARGET_MODULE = 'project_tasks';

    private ProjectProgressRollupRepositoryInterface $repository;

    public function __construct(
        PDO|ProjectProgressRollupRepositoryInterface $source,
        private ProjectProgressCalculator $calculator = new ProjectProgressCalculator(),
        ?string $tablePrefix = null,
        ?TierPrefixResolver $prefixResolver = null,
    ) {
        $this->repository = $source instanceof ProjectProgressRollupRepositoryInterface
            ? $source
            : new SqlProjectProgressRollupRepository($source, $tablePrefix, $prefixResolver);
    }

    /** {@inheritdoc} */
    public function supports(string $module): bool
    {
        return $module === self::TARGET_MODULE;
    }

    /** {@inheritdoc} */
    public function cascadeRollup(int $recordId): array
    {
        $parents = $this->repository->findTaskParentIds($recordId);
        if ($parents === null) {
            return ['cascaded' => false];
        }

        $stageId = $parents['stage_id'];
        $projectId = $parents['project_id'];
        if ($stageId !== null && $stageId > 0) {
            $this->recalculateStageProgress($stageId);
        }
        if ($projectId !== null && $projectId > 0) {
            $this->recalculateProjectProgress($projectId);
        }

        return [
            'cascaded'   => true,
            'stage_id'   => $stageId,
            'project_id' => $projectId,
        ];
    }

    public function recalculateStageProgress(int $stageId): void
    {
        $metrics = $this->calculator->calculateStageMetrics($this->repository->loadStageTasks($stageId));
        $this->repository->updateStageMetrics($stageId, $metrics['progress'], $metrics['actual_hours']);
    }

    public function recalculateProjectProgress(int $projectId): void
    {
        $metrics = $this->calculator->calculateProjectMetrics(
            $this->repository->loadProjectStages($projectId),
            $this->repository->loadProjectTasks($projectId)
        );
        $this->repository->updateProjectMetrics($projectId, $metrics['progress'], $metrics['actual_hours']);
    }
}
