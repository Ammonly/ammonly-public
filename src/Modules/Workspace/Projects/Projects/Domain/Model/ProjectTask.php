<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Projects\Projects\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain entity representing a Task within a Project Stage.
 *
 * @package App\Modules\Workspace\Projects\Projects\Domain\Model
 */
final readonly class ProjectTask
{
    /**
     * @param int         $id              Unique identifier of the task.
     * @param string      $name            Task summary or title.
     * @param int         $projectId       Identifier of the associated project.
     * @param int         $stageId         Identifier of the project stage.
     * @param string      $startDate       Scheduled start date and time.
     * @param string      $endDate         Target end date and time.
     * @param string      $status          Execution status code.
     * @param string      $priority        Priority classification.
     * @param string      $type            Task category.
     * @param float       $estimatedHours  Estimated effort in hours.
     * @param float       $actualHours     Actual logged time in hours.
     * @param int         $progress        Task completion percentage (0-100).
     * @param string|null $actualEndDate   Actual resolution timestamp.
     * @param string|null $internalNumber  System internal sequence identifier.
     * @param int|null    $parentTaskId    Optional parent task for sub-tasks.
     * @param int|null    $dependsOnTaskId Predecessor task for Gantt dependency ordering.
     * @param int         $owner           Assigned user identifier.
     */
    public function __construct(
        public int $id,
        public string $name,
        public int $projectId,
        public int $stageId,
        public string $startDate,
        public string $endDate,
        public string $status = 'planned',
        public string $priority = 'normal',
        public string $type = 'task',
        public float $estimatedHours = 0.0,
        public float $actualHours = 0.0,
        public int $progress = 0,
        public ?string $actualEndDate = null,
        public ?string $internalNumber = null,
        public ?int $parentTaskId = null,
        public ?int $dependsOnTaskId = null,
        public int $owner = 1,
    ) {
    }

    /**
     * Determines whether the task is completed.
     *
     * @return bool True if completed, false otherwise.
     */
    public function isCompleted(): bool
    {
        return $this->status === 'completed' || $this->progress >= 100;
    }
}
