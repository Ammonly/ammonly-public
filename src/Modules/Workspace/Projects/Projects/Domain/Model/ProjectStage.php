<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Projects\Projects\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain entity representing a Project Stage or Milestone in WBS hierarchy.
 *
 * @package App\Modules\Workspace\Projects\Projects\Domain\Model
 */
final readonly class ProjectStage
{
    /**
     * @param int         $id             Unique identifier of the stage.
     * @param string      $name           Stage or phase title.
     * @param int         $projectId      Identifier of the parent project.
     * @param string      $endDate        Deadline or scheduled end date.
     * @param int|null    $parentId       Optional parent stage identifier for sub-stages.
     * @param string      $type           Stage classification.
     * @param string      $status         Current execution status.
     * @param string      $priority       Priority level.
     * @param string|null $startDate      Planned start date.
     * @param string|null $actualEndDate  Actual completion date.
     * @param float       $progress       Completion percentage (0.00 to 100.00).
     * @param float       $estimatedHours Total estimated hours for the stage.
     * @param float       $actualHours    Total logged work hours.
     * @param bool        $isMilestone    Whether this stage represents a zero-duration milestone.
     * @param int         $sortOrder      Sorting position within the schedule.
     */
    public function __construct(
        public int $id,
        public string $name,
        public int $projectId,
        public string $endDate,
        public ?int $parentId = null,
        public string $type = 'development',
        public string $status = 'planned',
        public string $priority = 'normal',
        public ?string $startDate = null,
        public ?string $actualEndDate = null,
        public float $progress = 0.0,
        public float $estimatedHours = 0.0,
        public float $actualHours = 0.0,
        public bool $isMilestone = false,
        public int $sortOrder = 10,
    ) {
    }

    /**
     * Checks whether the stage is finished.
     *
     * @return bool True if completed, false otherwise.
     */
    public function isCompleted(): bool
    {
        return $this->status === 'completed';
    }
}
