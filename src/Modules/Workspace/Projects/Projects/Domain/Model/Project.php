<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Projects\Projects\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain entity representing a Project in the project management system.
 *
 * @package App\Modules\Workspace\Projects\Projects\Domain\Model
 */
final readonly class Project
{
    /**
     * @param int         $id              Unique identifier of the project.
     * @param string      $name            Project title or name.
     * @param string      $type            Project type classification.
     * @param string      $status          Current execution status.
     * @param string      $priority        Priority level.
     * @param string|null $startDate       Planned starting date.
     * @param string|null $targetEndDate   Planned deadline or target completion date.
     * @param string|null $actualEndDate   Actual project closing date.
     * @param float       $estimatedBudget Planned monetary budget.
     * @param float       $progress        Completion percentage (0.00 to 100.00).
     * @param float       $estimatedHours  Total estimated work time in hours.
     * @param float       $actualHours     Total actual hours logged by contributors.
     * @param string      $color           Visual color token for Gantt chart representation.
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $type = 'implementation',
        public string $status = 'planned',
        public string $priority = 'normal',
        public ?string $startDate = null,
        public ?string $targetEndDate = null,
        public ?string $actualEndDate = null,
        public float $estimatedBudget = 0.0,
        public float $progress = 0.0,
        public float $estimatedHours = 0.0,
        public float $actualHours = 0.0,
        public string $color = 'primary',
    ) {
    }

    /**
     * Checks whether the project is closed (completed or cancelled).
     *
     * @return bool True if closed, false otherwise.
     */
    public function isClosed(): bool
    {
        return $this->status === 'completed' || $this->status === 'cancelled';
    }

    /**
     * Calculates the hours variance between estimated and actual work time.
     *
     * @return float Positive value means under budget, negative means over budget.
     */
    public function getHoursVariance(): float
    {
        return $this->estimatedHours - $this->actualHours;
    }
}
