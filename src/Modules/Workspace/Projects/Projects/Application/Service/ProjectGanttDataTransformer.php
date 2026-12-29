<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Projects\Projects\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\SqlPicklistSemanticsRepository;
use App\Modules\Workspace\Projects\Projects\Domain\Model\Project;
use App\Modules\Workspace\Projects\Projects\Domain\Model\ProjectStage;
use App\Modules\Workspace\Projects\Projects\Domain\Model\ProjectTask;

/**
 * Transforms Project, Stages, and Tasks into standard hierarchical Gantt chart dataset
 * with status colors resolved from `#19 system_picklists` (`SqlPicklistSemanticsRepository`).
 *
 * @package App\Modules\Workspace\Projects\Projects\Application\Service
 */
final readonly class ProjectGanttDataTransformer
{
    private const string TYPE_STAGE = 'stage';
    private const string TYPE_MILESTONE = 'milestone';
    private const string TYPE_TASK = 'task';
    private const string DEFAULT_HEX_COLOR = '#4299e1';

    private SqlPicklistSemanticsRepository $picklistSemantics;

    public function __construct(?SqlPicklistSemanticsRepository $picklistSemantics = null)
    {
        $this->picklistSemantics = $picklistSemantics ?? SqlPicklistSemanticsRepository::fromActiveConnection();
    }

    /**
     * Transforms project hierarchy into interactive Gantt chart payload.
     *
     * @param Project            $project Project domain aggregate.
     * @param list<ProjectStage> $stages  List of project stages.
     * @param list<ProjectTask>  $tasks   List of project tasks.
     * @return array{
     *     project: array<string, mixed>,
     *     items: list<array<string, mixed>>,
     *     links: list<array<string, mixed>>
     * }
     */
    public function transform(Project $project, array $stages, array $tasks): array
    {
        $items = [];
        $links = [];

        foreach ($stages as $stage) {
            $isMilestone = $stage->isMilestone;
            $items[] = [
                'id'           => 'stage_' . $stage->id,
                'raw_id'       => $stage->id,
                'type'         => $isMilestone ? self::TYPE_MILESTONE : self::TYPE_STAGE,
                'text'         => $stage->name,
                'start_date'   => $stage->startDate ?? $project->startDate ?? date('Y-m-d'),
                'end_date'     => $stage->endDate,
                'progress'     => $stage->progress,
                'parent'       => $stage->parentId !== null ? 'stage_' . $stage->parentId : '0',
                'open'         => true,
                'is_milestone' => $isMilestone,
                'status'       => $stage->status,
                'color'        => $this->resolveStatusColor($stage->status, 'stage_status'),
            ];
        }

        foreach ($tasks as $task) {
            $taskId = 'task_' . $task->id;
            $parent = $task->parentTaskId !== null ? 'task_' . $task->parentTaskId : 'stage_' . $task->stageId;
            $items[] = [
                'id'              => $taskId,
                'raw_id'          => $task->id,
                'type'            => self::TYPE_TASK,
                'text'            => $task->name,
                'start_date'      => $task->startDate,
                'end_date'        => $task->endDate,
                'actual_end_date' => $task->actualEndDate,
                'progress'        => (float) $task->progress,
                'parent'          => $parent,
                'open'            => false,
                'status'          => $task->status,
                'priority'        => $task->priority,
                'estimated_hours' => $task->estimatedHours,
                'actual_hours'    => $task->actualHours,
                'owner'           => $task->owner,
                'color'           => $this->resolveStatusColor($task->status, 'task_status'),
            ];

            if ($task->dependsOnTaskId !== null && $task->dependsOnTaskId > 0) {
                $links[] = [
                    'id'     => 'link_' . $task->dependsOnTaskId . '_' . $task->id,
                    'source' => 'task_' . $task->dependsOnTaskId,
                    'target' => $taskId,
                    'type'   => '0',
                ];
            }
        }

        return [
            'project' => [
                'id'              => $project->id,
                'name'            => $project->name,
                'status'          => $project->status,
                'start_date'      => $project->startDate,
                'target_end_date' => $project->targetEndDate,
                'actual_end_date' => $project->actualEndDate,
                'progress'        => $project->progress,
                'estimated_hours' => $project->estimatedHours,
                'actual_hours'    => $project->actualHours,
                'color'           => $project->color,
            ],
            'items'   => $items,
            'links'   => $links,
        ];
    }

    /**
     * Resolves status bar hex color from `#19` picklist option metadata (`meta_json.hex_color` / `color`).
     */
    public function resolveStatusColor(string $status, string $picklistName = 'project_status'): string
    {
        return $this->picklistSemantics->getHexColor($picklistName, $status, self::DEFAULT_HEX_COLOR);
    }
}
