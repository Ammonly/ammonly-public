<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Projects\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Projects\Application\Service\ProjectGanttDataTransformer;
use App\Modules\Projects\Application\Repository\ProjectGanttRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Project Gantt Chart REST API Controller with CBAC and BOLA enforcement.
 *
 * @package App\Modules\Projects\Presentation\Api
 */
final readonly class ProjectGanttApiController
{
    use ApiResponseTrait;

    private const string ERR_UNAUTHENTICATED = 'Authentication required.';
    private const string ERR_ACCESS_DENIED = 'Access denied.';
    private const string ERR_PROJECT_NOT_FOUND = 'Project not found.';
    private const string ERR_STAGE_NOT_FOUND = 'Project stage not found.';

    public function __construct(
        private ProjectGanttDataTransformer $transformer,
        private Psr17Factory $psr17,
        private ProjectGanttRepositoryInterface $repository,
        private ?PermissionGuard $guard = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
    }

    /**
     * Returns Gantt tree dataset for a specific project.
     */
    public function actionProjectGantt(
        int $id,
        ?PermissionContext $context = null,
        ?ServerRequestInterface $request = null
    ): ResponseInterface {
        $ctx = $this->resolveContext($context, $request);
        $denied = $this->authorizeGanttAccess($ctx, 'projects');
        if ($denied !== null) {
            return $denied;
        }
        /** @var PermissionContext $ctx */
        /** @var PermissionGuard $guard */
        $guard = $this->guard;

        $project = $this->repository->fetchProjectRow($id, $ctx, $guard);
        if ($project === null) {
            return $this->jsonError($this->psr17, self::ERR_PROJECT_NOT_FOUND, 404);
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

        return $this->jsonSuccess($this->psr17, [
            'project_id'   => $id,
            'project_name' => (string) ($project['project_name'] ?? ''),
            'items'        => $formattedItems,
            'links'        => $transformed['links'],
            'total_items'  => count($formattedItems),
        ]);
    }

    /**
     * Returns Gantt dataset for a specific project stage.
     */
    public function actionStageGantt(
        int $id,
        ?PermissionContext $context = null,
        ?ServerRequestInterface $request = null
    ): ResponseInterface {
        $ctx = $this->resolveContext($context, $request);
        $denied = $this->authorizeGanttAccess($ctx, 'project_stages');
        if ($denied !== null) {
            return $denied;
        }
        /** @var PermissionContext $ctx */
        /** @var PermissionGuard $guard */
        $guard = $this->guard;

        $stage = $this->repository->fetchStageRow($id, $ctx, $guard);
        if ($stage === null || !$this->isStageParentProjectAccessible($stage, $ctx)) {
            return $this->jsonError($this->psr17, self::ERR_STAGE_NOT_FOUND, 404);
        }

        $tasks = $guard->canView($ctx, 'project_tasks', 'project_tasks')
            ? $this->repository->fetchStageTasks($id, $ctx, $guard)
            : [];
        $items = $this->buildStageGanttItems($stage, $tasks);

        return $this->jsonSuccess($this->psr17, [
            'stage_id'    => $id,
            'stage_name'  => (string) ($stage['stage_name'] ?? ''),
            'items'       => $items,
            'total_items' => count($items),
        ]);
    }

    private function authorizeGanttAccess(?PermissionContext $ctx, string $module): ?ResponseInterface
    {
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonError($this->psr17, self::ERR_UNAUTHENTICATED, 401);
        }

        return ($this->guard === null || !$this->guard->canView($ctx, $module, $module))
            ? $this->jsonError($this->psr17, self::ERR_ACCESS_DENIED, 403)
            : null;
    }

    /** @param array<string, mixed> $stage */
    private function isStageParentProjectAccessible(array $stage, PermissionContext $ctx): bool
    {
        $parentProjectId = (int) ($stage['project_id'] ?? 0);
        if ($parentProjectId <= 0) {
            return true;
        }
        if ($this->guard === null || !$this->guard->canView($ctx, 'projects', 'projects')) {
            return false;
        }

        return $this->repository->fetchProjectRow($parentProjectId, $ctx, $this->guard) !== null;
    }

    /**
     * Returns global Gantt dataset for all active projects using batched child queries (zero N+1).
     */
    public function actionAllProjectsGantt(
        ?PermissionContext $context = null,
        ?ServerRequestInterface $request = null
    ): ResponseInterface {
        $ctx = $this->resolveContext($context, $request);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonError($this->psr17, self::ERR_UNAUTHENTICATED, 401);
        }
        if ($this->guard === null || !$this->guard->canView($ctx, 'projects', 'projects')) {
            return $this->jsonError($this->psr17, self::ERR_ACCESS_DENIED, 403);
        }

        $projects = $this->repository->fetchAllActiveProjects(50, $ctx, $this->guard);
        $projectIds = array_values(array_map(static fn(array $p): int => (int) $p['id'], $projects));
        $stagesByProject = ($projectIds !== [] && $this->guard->canView($ctx, 'project_stages', 'project_stages'))
            ? $this->repository->fetchStagesByProjectIds($projectIds, $ctx, $this->guard)
            : [];
        $tasksByProject = ($projectIds !== [] && $this->guard->canView($ctx, 'project_tasks', 'project_tasks'))
            ? $this->repository->fetchTasksByProjectIds($projectIds, $ctx, $this->guard)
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

        return $this->jsonSuccess($this->psr17, [
            'items'       => $allItems,
            'links'       => $allLinks,
            'total_items' => count($allItems),
        ]);
    }

    private function resolveContext(
        ?PermissionContext $context,
        ?ServerRequestInterface $request = null
    ): ?PermissionContext {
        if ($context !== null) {
            return $context;
        }
        if ($request !== null) {
            $attr = $request->getAttribute(PermissionContext::class) ?? $request->getAttribute('permission_context');
            if ($attr instanceof PermissionContext) {
                return $attr;
            }
        }
        $req = $request ?? new ServerRequest('GET', '/api/v1/projects/gantt');

        return $this->contextFactory?->createFromRequest($req);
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

        $items = [
            [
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
            ],
        ];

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

        return [
            'id'           => 'project_' . $projId,
            'raw_id'       => $projId,
            'type'         => 'project',
            'name'         => (string) ($project['project_name'] ?? 'Project #' . $projId),
            'text'         => (string) ($project['project_name'] ?? 'Project #' . $projId),
            'start'        => (string) ($project['start_date'] ?? date('Y-m-d')),
            'start_date'   => (string) ($project['start_date'] ?? date('Y-m-d')),
            'end'          => (string) ($project['target_end_date'] ?? date('Y-m-d', strtotime('+30 days'))),
            'end_date'     => (string) ($project['target_end_date'] ?? date('Y-m-d', strtotime('+30 days'))),
            'progress'     => (float) ($project['progress'] ?? 0.0),
            'parent'       => '0',
            'parent_id'    => null,
            'status'       => (string) ($project['project_status'] ?? 'planned'),
            'color'        => '#206bc4',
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
