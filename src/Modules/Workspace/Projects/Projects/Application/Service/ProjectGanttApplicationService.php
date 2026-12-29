<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Projects\Projects\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Projects\Projects\Application\Repository\ProjectGanttRepositoryInterface;
use InvalidArgumentException;

/**
 * Application service assembling CBAC/BOLA-authorized Gantt datasets for single projects,
 * individual stages, and batched global project portfolios.
 */
final readonly class ProjectGanttApplicationService
{
    public function __construct(
        private ProjectGanttDataTransformer $transformer,
        private ProjectGanttRepositoryInterface $repository,
    ) {
    }

    public static function fromSource(ProjectGanttDataTransformer $transformer, object $source): self
    {
        if ($source instanceof self) {
            return $source;
        }
        if ($source instanceof ProjectGanttRepositoryInterface) {
            return new self($transformer, $source);
        }

        throw new InvalidArgumentException('Unsupported Project Gantt repository source.');
    }

    /** @return array<string, mixed>|null */
    public function buildProjectGanttDataset(int $id, PermissionContext $ctx, PermissionGuard $guard): ?array
    {
        $project = $this->repository->fetchProjectRow($id, $ctx, $guard);
        if ($project === null) {
            return null;
        }

        $stages = $guard->canView($ctx, 'project_stages', 'project_stages')
            ? $this->repository->fetchProjectStages($id, $ctx, $guard)
            : [];
        $tasks = $guard->canView($ctx, 'project_tasks', 'project_tasks')
            ? $this->repository->fetchProjectTasks($id, $ctx, $guard)
            : [];

        $projectModel = $this->repository->hydrateProject($project);
        $stageModels = array_map($this->repository->hydrateStage(...), $stages);
        $taskModels = array_map($this->repository->hydrateTask(...), $tasks);

        $transformed = $this->transformer->transform($projectModel, $stageModels, $taskModels);
        $formattedItems = [$this->createProjectRootItem($project)];
        foreach ($transformed['items'] as $item) {
            $formattedItems[] = $this->formatGanttItem($item);
        }

        return [
            'project_id'   => $id,
            'project_name' => (string) ($project['project_name'] ?? ''),
            'items'        => $formattedItems,
            'links'        => $transformed['links'],
            'total_items'  => count($formattedItems),
        ];
    }

    /** @return array<string, mixed>|null */
    public function buildStageGanttDataset(int $id, PermissionContext $ctx, PermissionGuard $guard): ?array
    {
        $stage = $this->repository->fetchStageRow($id, $ctx, $guard);
        if ($stage === null || !$this->isStageParentProjectAccessible($stage, $ctx, $guard)) {
            return null;
        }

        $tasks = $guard->canView($ctx, 'project_tasks', 'project_tasks')
            ? $this->repository->fetchStageTasks($id, $ctx, $guard)
            : [];
        $items = $this->buildStageGanttItems($stage, $tasks);

        return [
            'stage_id'    => $id,
            'stage_name'  => (string) ($stage['stage_name'] ?? ''),
            'items'       => $items,
            'total_items' => count($items),
        ];
    }

    /** @return array<string, mixed> */
    public function buildAllProjectsGanttDataset(PermissionContext $ctx, PermissionGuard $guard): array
    {
        $projects = $this->repository->fetchAllActiveProjects(50, $ctx, $guard);
        $projectIds = array_values(array_map(static fn(array $p): int => (int) $p['id'], $projects));
        $stagesByProject = ($projectIds !== [] && $guard->canView($ctx, 'project_stages', 'project_stages'))
            ? $this->repository->fetchStagesByProjectIds($projectIds, $ctx, $guard)
            : [];
        $tasksByProject = ($projectIds !== [] && $guard->canView($ctx, 'project_tasks', 'project_tasks'))
            ? $this->repository->fetchTasksByProjectIds($projectIds, $ctx, $guard)
            : [];

        $allItems = [];
        $allLinks = [];
        foreach ($projects as $project) {
            $projId = (int) $project['id'];
            $projectModel = $this->repository->hydrateProject($project);
            $stageModels = array_map($this->repository->hydrateStage(...), $stagesByProject[$projId] ?? []);
            $taskModels = array_map($this->repository->hydrateTask(...), $tasksByProject[$projId] ?? []);

            $transformed = $this->transformer->transform($projectModel, $stageModels, $taskModels);
            $allItems[] = $this->createProjectRootItem($project);
            foreach ($transformed['items'] as $item) {
                $allItems[] = $this->formatGanttItem($item);
            }
            if ($transformed['links'] !== []) {
                array_push($allLinks, ...$transformed['links']);
            }
        }

        return [
            'items'       => $allItems,
            'links'       => $allLinks,
            'total_items' => count($allItems),
        ];
    }

    /** @param array<string, mixed> $stage */
    private function isStageParentProjectAccessible(
        array $stage,
        PermissionContext $ctx,
        PermissionGuard $guard,
    ): bool {
        $parentProjectId = (int) ($stage['project_id'] ?? 0);
        if ($parentProjectId <= 0) {
            return true;
        }
        if (!$guard->canView($ctx, 'projects', 'projects')) {
            return false;
        }

        return $this->repository->fetchProjectRow($parentProjectId, $ctx, $guard) !== null;
    }

    /**
     * @param array<string, mixed>       $stage
     * @param list<array<string, mixed>> $tasks
     * @return list<array<string, mixed>>
     */
    private function buildStageGanttItems(array $stage, array $tasks): array
    {
        $stageId = (int) $stage['id'];
        $stageNodeId = 'stage_' . $stageId;
        $items = [[
            'id'           => $stageNodeId,
            'name'         => (string) ($stage['stage_name'] ?? 'Stage #' . $stageId),
            'start'        => (string) ($stage['start_date'] ?? date('Y-m-d')),
            'end'          => (string) ($stage['end_date'] ?? date('Y-m-d', strtotime('+7 days'))),
            'progress'     => (float) ($stage['progress'] ?? 0.0),
            'dependencies' => '',
            'custom_class' => 'gantt-stage',
            'type'         => 'stage',
            'record_id'    => $stageId,
            'status'       => (string) ($stage['stage_status'] ?? 'planned'),
            'is_milestone' => (bool) ($stage['is_milestone'] ?? false),
        ]];

        foreach ($tasks as $task) {
            $taskId = (int) $task['id'];
            $dep = !empty($task['depends_on_task_id']) ? 'task_' . (int) $task['depends_on_task_id'] : '';
            $items[] = [
                'id'           => 'task_' . $taskId,
                'name'         => (string) ($task['task_name'] ?? 'Task #' . $taskId),
                'start'        => (string) ($task['start_date'] ?? $stage['start_date'] ?? date('Y-m-d')),
                'end'          => (string) ($task['end_date'] ?? $stage['end_date'] ?? date('Y-m-d')),
                'progress'     => (float) ($task['progress'] ?? 0.0),
                'dependencies' => $dep,
                'custom_class' => 'gantt-task gantt-status-' . ($task['task_status'] ?? 'planned'),
                'type'         => 'task',
                'record_id'    => $taskId,
                'parent_id'    => $stageNodeId,
                'status'       => (string) ($task['task_status'] ?? 'planned'),
                'priority'     => (string) ($task['priority'] ?? 'normal'),
            ];
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $project
     * @return array<string, mixed>
     */
    private function createProjectRootItem(array $project): array
    {
        $projId = (int) $project['id'];
        $name = (string) ($project['project_name'] ?? 'Project #' . $projId);
        $start = (string) ($project['start_date'] ?? date('Y-m-d'));
        $end = (string) ($project['target_end_date'] ?? date('Y-m-d', strtotime('+30 days')));

        return [
            'id'         => 'project_' . $projId,
            'raw_id'     => $projId,
            'type'       => 'project',
            'name'       => $name,
            'text'       => $name,
            'start'      => $start,
            'start_date' => $start,
            'end'        => $end,
            'end_date'   => $end,
            'progress'   => (float) ($project['progress'] ?? 0.0),
            'parent'     => '0',
            'parent_id'  => null,
            'status'     => (string) ($project['project_status'] ?? 'planned'),
            'color'      => '#206bc4',
        ];
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function formatGanttItem(array $item): array
    {
        return array_merge($item, [
            'name'      => $item['text'] ?? ($item['name'] ?? ''),
            'start'     => $item['start_date'] ?? ($item['start'] ?? ''),
            'end'       => $item['end_date'] ?? ($item['end'] ?? ''),
            'parent_id' => $item['parent'] !== '0' ? $item['parent'] : null,
        ]);
    }
}
