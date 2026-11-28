<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Projects\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Contract\KanbanCascadeRollupInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Projects\Domain\Model\ProjectStage;
use App\Modules\Projects\Domain\Model\ProjectTask;
use PDO;

/**
 * Cascading progress rollup handler for Project Tasks Kanban card transitions.
 *
 * Recalculates stage and project percentage progress and actual hours when a task card moves.
 *
 * @package App\Modules\Projects\Application\Service
 */
final readonly class ProjectTaskKanbanRollupService implements KanbanCascadeRollupInterface
{
    private const string TARGET_MODULE = 'project_tasks';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        private ProjectProgressCalculator $calculator = new ProjectProgressCalculator(),
        ?string $tablePrefix = null,
        ?TierPrefixResolver $prefixResolver = null,
    ) {
        $resolved = $tablePrefix
            ?? ($prefixResolver ?? new TierPrefixResolver())->resolvePrefix(self::TARGET_MODULE);
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolved);
    }

    /**
     * {@inheritdoc}
     */
    public function supports(string $module): bool
    {
        return $module === self::TARGET_MODULE;
    }

    /**
     * {@inheritdoc}
     */
    public function cascadeRollup(int $recordId): array
    {
        $rawTasksTable = $this->tasksTable();
        $quotedTasksTable = SqlIdentifierValidator::quote($rawTasksTable);
        $accessSql = $this->specialAccessSql($rawTasksTable);

        $stmt = $this->pdo->prepare(
            "SELECT `project_id`, `stage_id` FROM {$quotedTasksTable} WHERE `id` = :id{$accessSql} LIMIT 1"
        );
        $stmt->execute([':id' => $recordId]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($task)) {
            return ['cascaded' => false];
        }

        $stageId = isset($task['stage_id']) ? (int) $task['stage_id'] : null;
        $projectId = isset($task['project_id']) ? (int) $task['project_id'] : null;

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

    /**
     * Recalculates single stage progress based on active child tasks.
     *
     * @param int $stageId Project stage primary key.
     */
    public function recalculateStageProgress(int $stageId): void
    {
        $rawTasksTable = $this->tasksTable();
        $quotedTasksTable = SqlIdentifierValidator::quote($rawTasksTable);
        $tasksAccessSql = $this->specialAccessSql($rawTasksTable);

        $stmt = $this->pdo->prepare(
            'SELECT `id`, `project_id`, `stage_id`, `task_name`, `start_date`, `end_date`, ' .
            '`progress`, `task_status`, `priority`, `estimated_hours`, `actual_hours` ' .
            "FROM {$quotedTasksTable} WHERE `stage_id` = :sid{$tasksAccessSql}"
        );
        $stmt->execute([':sid' => $stageId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $taskModels = $this->hydrateTaskModels($rows);
        $metrics = $this->calculator->calculateStageMetrics($taskModels);

        $rawStagesTable = $this->stagesTable();
        $quotedStagesTable = SqlIdentifierValidator::quote($rawStagesTable);
        $stagesAccessSql = $this->specialAccessSql($rawStagesTable);
        $updateSql = "UPDATE {$quotedStagesTable} " .
            "SET `progress` = :prog, `actual_hours` = :act WHERE `id` = :id{$stagesAccessSql}";
        $this->pdo->prepare($updateSql)->execute([
            ':prog' => $metrics['progress'],
            ':act'  => round($metrics['actual_hours'], 2),
            ':id'   => $stageId,
        ]);
    }

    /**
     * Recalculates single project progress based on active child stages and tasks.
     *
     * @param int $projectId Project primary key.
     */
    public function recalculateProjectProgress(int $projectId): void
    {
        $stageModels = $this->loadProjectStages($projectId);
        $taskModels = $this->loadProjectTasks($projectId);
        $metrics = $this->calculator->calculateProjectMetrics($stageModels, $taskModels);

        $rawProjectsTable = $this->projectsTable();
        $quotedProjectsTable = SqlIdentifierValidator::quote($rawProjectsTable);
        $projectsAccessSql = $this->specialAccessSql($rawProjectsTable);
        $updateSql = "UPDATE {$quotedProjectsTable} " .
            "SET `progress` = :prog, `actual_hours` = :act WHERE `id` = :id{$projectsAccessSql}";
        $this->pdo->prepare($updateSql)->execute([
            ':prog' => $metrics['progress'],
            ':act'  => round($metrics['actual_hours'], 2),
            ':id'   => $projectId,
        ]);
    }

    /**
     * @return array<int, ProjectStage>
     */
    private function loadProjectStages(int $projectId): array
    {
        $rawStagesTable = $this->stagesTable();
        $quotedStagesTable = SqlIdentifierValidator::quote($rawStagesTable);
        $accessSql = $this->specialAccessSql($rawStagesTable);

        $stmt = $this->pdo->prepare(
            'SELECT `id`, `project_id`, `stage_name`, `end_date`, `progress`, ' .
            '`stage_status`, `estimated_hours`, `actual_hours`, `is_milestone` ' .
            "FROM {$quotedStagesTable} WHERE `project_id` = :pid{$accessSql}"
        );
        $stmt->execute([':pid' => $projectId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stages = [];
        foreach ($rows as $r) {
            $stages[] = new ProjectStage(
                id: (int) $r['id'],
                name: (string) ($r['stage_name'] ?? ''),
                projectId: (int) ($r['project_id'] ?? 0),
                endDate: (string) ($r['end_date'] ?? date('Y-m-d')),
                status: (string) ($r['stage_status'] ?? 'planned'),
                progress: (float) ($r['progress'] ?? 0.0),
                estimatedHours: (float) ($r['estimated_hours'] ?? 0.0),
                actualHours: (float) ($r['actual_hours'] ?? 0.0),
                isMilestone: !empty($r['is_milestone']),
            );
        }

        return $stages;
    }

    /**
     * @return array<int, ProjectTask>
     */
    private function loadProjectTasks(int $projectId): array
    {
        $rawTasksTable = $this->tasksTable();
        $quotedTasksTable = SqlIdentifierValidator::quote($rawTasksTable);
        $accessSql = $this->specialAccessSql($rawTasksTable);

        $stmtTasks = $this->pdo->prepare(
            'SELECT `id`, `project_id`, `stage_id`, `task_name`, `start_date`, `end_date`, ' .
            '`progress`, `task_status`, `priority`, `estimated_hours`, `actual_hours` ' .
            "FROM {$quotedTasksTable} WHERE `project_id` = :pid{$accessSql}"
        );
        $stmtTasks->execute([':pid' => $projectId]);

        return $this->hydrateTaskModels($stmtTasks->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, ProjectTask>
     */
    private function hydrateTaskModels(array $rows): array
    {
        $tasks = [];
        foreach ($rows as $r) {
            $tasks[] = new ProjectTask(
                id: (int) $r['id'],
                name: (string) ($r['task_name'] ?? ''),
                projectId: (int) ($r['project_id'] ?? 0),
                stageId: (int) ($r['stage_id'] ?? 0),
                startDate: (string) ($r['start_date'] ?? date('Y-m-d')),
                endDate: (string) ($r['end_date'] ?? date('Y-m-d')),
                status: (string) ($r['task_status'] ?? 'planned'),
                priority: (string) ($r['priority'] ?? 'normal'),
                estimatedHours: (float) ($r['estimated_hours'] ?? 0.0),
                actualHours: (float) ($r['actual_hours'] ?? 0.0),
                progress: (int) ($r['progress'] ?? 0),
            );
        }

        return $tasks;
    }

    private function specialAccessSql(string $rawTable): string
    {
        return SqlTableSchemaHelper::hasColumn($this->pdo, $rawTable, 'special_access')
            ? ' AND `special_access` = 1'
            : '';
    }

    private function projectsTable(): string
    {
        return $this->tablePrefix . 'mod_projects_records';
    }

    private function stagesTable(): string
    {
        return $this->tablePrefix . 'mod_project_stages_records';
    }

    private function tasksTable(): string
    {
        return $this->tablePrefix . 'mod_project_tasks_records';
    }
}
