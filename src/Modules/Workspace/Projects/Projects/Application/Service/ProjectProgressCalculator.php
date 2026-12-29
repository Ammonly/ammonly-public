<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Projects\Projects\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\SqlPicklistSemanticsRepository;
use App\Modules\Workspace\Projects\Projects\Domain\Model\ProjectStage;
use App\Modules\Workspace\Projects\Projects\Domain\Model\ProjectTask;

/**
 * Application service calculating task progress, stage rollups, and project health metrics
 * using `#19 system_picklists` semantics (`stage_category`, `default_probability`, `meta_json`).
 *
 * @package App\Modules\Workspace\Projects\Projects\Application\Service
 */
final readonly class ProjectProgressCalculator
{
    private const string PICKLIST_TASK = 'task_status';
    private const string PICKLIST_STAGE = 'stage_status';
    private const string PICKLIST_PROJECT = 'project_status';

    private SqlPicklistSemanticsRepository $picklistSemantics;

    public function __construct(?SqlPicklistSemanticsRepository $picklistSemantics = null)
    {
        $this->picklistSemantics = $picklistSemantics ?? SqlPicklistSemanticsRepository::fromActiveConnection();
    }

    /**
     * Calculates task progress percentage based on picklist option semantics and logged hours.
     */
    public function calculateTaskProgress(
        string $status,
        int $currentProgress,
        float $estimatedHours,
        float $actualHours
    ): int {
        $opt = $this->picklistSemantics->getOptionSemantics(self::PICKLIST_TASK, $status)
            ?? $this->picklistSemantics->getOptionSemantics(self::PICKLIST_PROJECT, $status);
        $category = strtolower((string) ($opt['stage_category'] ?? 'open'));
        $defaultProb = $opt['default_probability'] ?? null;
        if ($category === 'won' || $category === 'lost' || $category === 'cancelled') {
            return $category === 'won' ? max(0, min(100, $defaultProb ?? 100)) : 0;
        }

        return self::computeOpenTaskProgress(
            is_array($opt['meta'] ?? null) ? $opt['meta'] : [],
            $category,
            $defaultProb,
            $currentProgress,
            $estimatedHours,
            $actualHours
        );
    }

    /** @param array<string, mixed> $meta */
    private static function computeOpenTaskProgress(
        array $meta,
        string $category,
        ?int $defaultProb,
        int $currentProgress,
        float $estimatedHours,
        float $actualHours
    ): int {
        $role = strtolower((string) ($meta['progress_role'] ?? ''));
        $minProg = isset($meta['min_progress']) && is_numeric($meta['min_progress'])
            ? (int) $meta['min_progress']
            : null;
        $maxProg = isset($meta['max_progress']) && is_numeric($meta['max_progress']) ? (int) $meta['max_progress'] : 99;
        if ($role === 'review' || $currentProgress > 0) {
            $reviewMin = $minProg ?? ($defaultProb ?? 90);

            return $role === 'review' ? max($reviewMin, min($maxProg, $currentProgress)) : min(99, $currentProgress);
        }
        if ($role === 'active' && $estimatedHours > 0.0) {
            return max($minProg ?? 10, min($maxProg, (int) round(($actualHours / $estimatedHours) * 100)));
        }

        return ($defaultProb !== null && $role === '' && $category === 'open') ? max(0, min(100, $defaultProb)) : 0;
    }

    /**
     * Computes aggregated metrics and progress for a single project stage from active child tasks.
     *
     * @param list<ProjectTask> $tasks List of tasks assigned to this stage.
     * @return array{estimated_hours: float, actual_hours: float, progress: float, recommended_status: string}
     */
    public function calculateStageMetrics(array $tasks): array
    {
        $excluded = array_map(
            'strtolower',
            $this->picklistSemantics->getValuesByCategories(self::PICKLIST_TASK, ['lost', 'cancelled'])
        );
        $activeTasks = array_values(array_filter(
            $tasks,
            static fn(ProjectTask $t): bool => !in_array(strtolower(trim($t->status)), $excluded, true)
        ));
        $initialStatus = $this->resolveStatusByRole('initial', 'open', 'planned');

        if ($activeTasks === []) {
            return [
                'estimated_hours'    => 0.0,
                'actual_hours'       => 0.0,
                'progress'           => 0.0,
                'recommended_status' => $initialStatus,
            ];
        }

        $totals = $this->aggregateTasks($activeTasks);
        $progress = $totals['estimated'] > 0.0
            ? round($totals['weighted_sum'] / $totals['estimated'], 2)
            : round($totals['simple_sum'] / count($activeTasks), 2);

        $status = $initialStatus;
        if ($totals['all_completed']) {
            $status = $this->resolveStatusByRole('completed', 'won', 'completed');
        } elseif ($totals['any_active']) {
            $status = $this->resolveStatusByRole('active', 'open', 'in_progress');
        }

        return [
            'estimated_hours'    => round($totals['estimated'], 2),
            'actual_hours'       => round($totals['actual'], 2),
            'progress'           => min(100.0, max(0.0, $progress)),
            'recommended_status' => $status,
        ];
    }

    /**
     * Computes project-level metrics from all stages and tasks (excluding cancelled/lost stages and tasks).
     *
     * @param list<ProjectStage> $stages List of project stages.
     * @param list<ProjectTask>  $tasks  List of all project tasks.
     * @return array{estimated_hours: float, actual_hours: float, progress: float, recommended_status: string}
     */
    public function calculateProjectMetrics(array $stages, array $tasks): array
    {
        $stageMetrics = $this->calculateStageMetrics($tasks);
        if ($tasks !== [] || $stages === []) {
            return $stageMetrics;
        }

        $excludedStages = array_map(
            'strtolower',
            $this->picklistSemantics->getValuesByCategories(self::PICKLIST_STAGE, ['lost', 'cancelled'])
        );
        $activeStages = array_values(array_filter(
            $stages,
            static fn(ProjectStage $s): bool => !in_array(strtolower(trim($s->status)), $excludedStages, true)
        ));
        if ($activeStages !== []) {
            $stageProgSum = array_reduce(
                $activeStages,
                static fn(float $c, ProjectStage $s): float => $c + $s->progress,
                0.0
            );
            $stageMetrics['progress'] = round($stageProgSum / count($activeStages), 2);
        }

        return $stageMetrics;
    }

    /**
     * @param list<ProjectTask> $tasks
     * @return array{
     *     estimated: float, actual: float, weighted_sum: float,
     *     simple_sum: int, all_completed: bool, any_active: bool
     * }
     */
    private function aggregateTasks(array $tasks): array
    {
        $estimated = 0.0;
        $actual = 0.0;
        $weightedSum = 0.0;
        $simpleSum = 0;
        $allCompleted = true;
        $anyActive = false;

        foreach ($tasks as $task) {
            $estimated += $task->estimatedHours;
            $actual += $task->actualHours;
            $weightedSum += ($task->progress * $task->estimatedHours);
            $simpleSum += $task->progress;

            $opt = $this->picklistSemantics->getOptionSemantics(self::PICKLIST_TASK, $task->status)
                ?? $this->picklistSemantics->getOptionSemantics(self::PICKLIST_PROJECT, $task->status);
            $category = strtolower((string) ($opt['stage_category'] ?? 'open'));
            $role = strtolower((string) ($opt['meta']['progress_role'] ?? ''));

            if ($category !== 'won') {
                $allCompleted = false;
            }
            if ($role === 'active' || $role === 'review') {
                $anyActive = true;
            }
        }

        return [
            'estimated'     => $estimated,
            'actual'        => $actual,
            'weighted_sum'  => $weightedSum,
            'simple_sum'    => $simpleSum,
            'all_completed' => $allCompleted,
            'any_active'    => $anyActive,
        ];
    }

    private function resolveStatusByRole(string $role, string $fallbackCategory, string $fallbackValue): string
    {
        $options = $this->picklistSemantics->getOptionsSemantics(self::PICKLIST_STAGE);
        foreach ($options as $val => $opt) {
            if (strtolower((string) ($opt['meta']['progress_role'] ?? '')) === $role) {
                return (string) $val;
            }
        }
        foreach ($options as $val => $opt) {
            if (strtolower($opt['stage_category']) === $fallbackCategory) {
                return (string) $val;
            }
        }

        return $fallbackValue;
    }
}
