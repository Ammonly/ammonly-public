<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Projects\Projects\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Projects\Projects\Domain\Model\ProjectStage;
use App\Modules\Workspace\Projects\Projects\Domain\Model\ProjectTask;
use App\Modules\Workspace\Projects\Projects\Domain\Repository\ProjectProgressRollupRepositoryInterface;
use PDO;

/**
 * SQL implementation loading active Project tasks/stages and persisting recalculated rollup metrics.
 */
final readonly class SqlProjectProgressRollupRepository implements ProjectProgressRollupRepositoryInterface
{
    private const string TARGET_MODULE = 'project_tasks';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        ?TierPrefixResolver $prefixResolver = null,
    ) {
        $resolved = $tablePrefix ?? ($prefixResolver ?? new TierPrefixResolver())->resolvePrefix(self::TARGET_MODULE);
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolved);
    }

    public function findTaskParentIds(int $taskId): ?array
    {
        $rawTable = $this->tasksTable();
        $quotedTable = SqlIdentifierValidator::quote($rawTable);
        $accessSql = $this->specialAccessSql($rawTable);
        $stmt = $this->pdo->prepare(
            "SELECT `project_id`, `stage_id` FROM {$quotedTable} WHERE `id` = :id{$accessSql} LIMIT 1"
        );
        $stmt->execute([':id' => $taskId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'stage_id'   => isset($row['stage_id']) ? (int) $row['stage_id'] : null,
            'project_id' => isset($row['project_id']) ? (int) $row['project_id'] : null,
        ];
    }

    public function loadStageTasks(int $stageId): array
    {
        $rawTable = $this->tasksTable();
        $quotedTable = SqlIdentifierValidator::quote($rawTable);
        $accessSql = $this->specialAccessSql($rawTable);
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `project_id`, `stage_id`, `task_name`, `start_date`, `end_date`, '
            . '`progress`, `task_status`, `priority`, `estimated_hours`, `actual_hours` '
            . "FROM {$quotedTable} WHERE `stage_id` = :sid{$accessSql}"
        );
        $stmt->execute([':sid' => $stageId]);

        return $this->hydrateTaskModels($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function loadProjectStages(int $projectId): array
    {
        $rawTable = $this->stagesTable();
        $quotedTable = SqlIdentifierValidator::quote($rawTable);
        $accessSql = $this->specialAccessSql($rawTable);
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `project_id`, `stage_name`, `end_date`, `progress`, '
            . '`stage_status`, `estimated_hours`, `actual_hours`, `is_milestone` '
            . "FROM {$quotedTable} WHERE `project_id` = :pid{$accessSql}"
        );
        $stmt->execute([':pid' => $projectId]);

        $stages = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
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

    public function loadProjectTasks(int $projectId): array
    {
        $rawTable = $this->tasksTable();
        $quotedTable = SqlIdentifierValidator::quote($rawTable);
        $accessSql = $this->specialAccessSql($rawTable);
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `project_id`, `stage_id`, `task_name`, `start_date`, `end_date`, '
            . '`progress`, `task_status`, `priority`, `estimated_hours`, `actual_hours` '
            . "FROM {$quotedTable} WHERE `project_id` = :pid{$accessSql}"
        );
        $stmt->execute([':pid' => $projectId]);

        return $this->hydrateTaskModels($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function updateStageMetrics(int $stageId, float $progress, float $actualHours): void
    {
        $rawTable = $this->stagesTable();
        $quotedTable = SqlIdentifierValidator::quote($rawTable);
        $accessSql = $this->specialAccessSql($rawTable);
        $this->pdo->prepare(
            "UPDATE {$quotedTable} SET `progress` = :prog, `actual_hours` = :act WHERE `id` = :id{$accessSql}"
        )->execute([':prog' => $progress, ':act' => round($actualHours, 2), ':id' => $stageId]);
    }

    public function updateProjectMetrics(int $projectId, float $progress, float $actualHours): void
    {
        $rawTable = $this->projectsTable();
        $quotedTable = SqlIdentifierValidator::quote($rawTable);
        $accessSql = $this->specialAccessSql($rawTable);
        $this->pdo->prepare(
            "UPDATE {$quotedTable} SET `progress` = :prog, `actual_hours` = :act WHERE `id` = :id{$accessSql}"
        )->execute([':prog' => $progress, ':act' => round($actualHours, 2), ':id' => $projectId]);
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
