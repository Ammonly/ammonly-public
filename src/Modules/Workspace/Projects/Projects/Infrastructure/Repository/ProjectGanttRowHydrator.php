<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Projects\Projects\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Projects\Projects\Domain\Model\Project;
use App\Modules\Workspace\Projects\Projects\Domain\Model\ProjectStage;
use App\Modules\Workspace\Projects\Projects\Domain\Model\ProjectTask;

/**
 * Hydrates immutable Project, ProjectStage, and ProjectTask domain entities from SQL rows.
 */
final readonly class ProjectGanttRowHydrator
{
    /** @param array<string, mixed> $row */
    public static function hydrateProject(array $row): Project
    {
        return new Project(
            id: (int) $row['id'],
            name: (string) ($row['project_name'] ?? ''),
            type: (string) ($row['project_type'] ?? 'implementation'),
            status: (string) ($row['project_status'] ?? 'planned'),
            priority: (string) ($row['priority'] ?? 'normal'),
            startDate: isset($row['start_date']) ? (string) $row['start_date'] : null,
            targetEndDate: isset($row['target_end_date']) ? (string) $row['target_end_date'] : null,
            actualEndDate: isset($row['actual_end_date']) ? (string) $row['actual_end_date'] : null,
            estimatedBudget: (float) ($row['estimated_budget'] ?? 0.0),
            progress: (float) ($row['progress'] ?? 0.0),
            estimatedHours: (float) ($row['estimated_hours'] ?? 0.0),
            actualHours: (float) ($row['actual_hours'] ?? 0.0),
            color: (string) ($row['color'] ?? 'primary'),
        );
    }

    /** @param array<string, mixed> $row */
    public static function hydrateStage(array $row): ProjectStage
    {
        return new ProjectStage(
            id: (int) $row['id'],
            name: (string) ($row['stage_name'] ?? ''),
            projectId: (int) ($row['project_id'] ?? 0),
            endDate: (string) ($row['end_date'] ?? date('Y-m-d')),
            parentId: isset($row['parent_id']) ? (int) $row['parent_id'] : null,
            type: (string) ($row['stage_type'] ?? 'development'),
            status: (string) ($row['stage_status'] ?? 'planned'),
            priority: (string) ($row['priority'] ?? 'normal'),
            startDate: isset($row['start_date']) ? (string) $row['start_date'] : null,
            actualEndDate: isset($row['actual_end_date']) ? (string) $row['actual_end_date'] : null,
            progress: (float) ($row['progress'] ?? 0.0),
            estimatedHours: (float) ($row['estimated_hours'] ?? 0.0),
            actualHours: (float) ($row['actual_hours'] ?? 0.0),
            isMilestone: !empty($row['is_milestone']),
            sortOrder: (int) ($row['sort_order'] ?? 10),
        );
    }

    /** @param array<string, mixed> $row */
    public static function hydrateTask(array $row): ProjectTask
    {
        return new ProjectTask(
            id: (int) $row['id'],
            name: (string) ($row['task_name'] ?? ''),
            projectId: (int) ($row['project_id'] ?? 0),
            stageId: (int) ($row['stage_id'] ?? 0),
            startDate: (string) ($row['start_date'] ?? date('Y-m-d')),
            endDate: (string) ($row['end_date'] ?? date('Y-m-d')),
            status: (string) ($row['task_status'] ?? 'planned'),
            priority: (string) ($row['priority'] ?? 'normal'),
            type: (string) ($row['task_type'] ?? 'task'),
            estimatedHours: (float) ($row['estimated_hours'] ?? 0.0),
            actualHours: (float) ($row['actual_hours'] ?? 0.0),
            progress: (int) ($row['progress'] ?? 0),
            actualEndDate: isset($row['actual_end_date']) ? (string) $row['actual_end_date'] : null,
            internalNumber: isset($row['internal_number']) ? (string) $row['internal_number'] : null,
            parentTaskId: isset($row['parent_task_id']) ? (int) $row['parent_task_id'] : null,
            dependsOnTaskId: isset($row['depends_on_task_id']) ? (int) $row['depends_on_task_id'] : null,
            owner: (int) ($row['owner'] ?? 0),
        );
    }
}
