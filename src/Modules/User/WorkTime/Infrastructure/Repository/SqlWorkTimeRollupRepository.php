<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\WorkTime\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlPicklistSemanticsRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * SQL rollup persistence adapter aggregating logged work hours into project tasks, stages, and projects
 * using dynamic tier prefixes (`TierPrefixResolver`) and `#19 work_time_status` semantics.
 *
 * @package App\Modules\WorkTime\Infrastructure\Repository
 */
final readonly class SqlWorkTimeRollupRepository
{
    private const string WORK_TIME_SUFFIX = 'mod_work_time_records';
    private const string TASKS_SUFFIX = 'mod_project_tasks_records';
    private const string STAGES_SUFFIX = 'mod_project_stages_records';
    private const string PROJECTS_SUFFIX = 'mod_projects_records';
    private const string PICKLIST_WORK_TIME_STATUS = 'work_time_status';

    private string $tablePrefix;
    private SqlPicklistSemanticsRepository $picklistSemantics;

    public function __construct(
        private PDO $pdo,
        ?TierPrefixResolver $prefixResolver = null,
        ?SqlPicklistSemanticsRepository $picklistSemantics = null,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = self::resolveEffectivePrefix($pdo, $prefixResolver, $tablePrefix);
        $this->picklistSemantics = $picklistSemantics
            ?? new SqlPicklistSemanticsRepository($pdo, $this->tablePrefix);
    }

    public function rollupTaskHours(int $taskId): float
    {
        $wtTable = SqlIdentifierValidator::assertIdentifier($this->tablePrefix . self::WORK_TIME_SUFFIX);
        $tasksTable = SqlIdentifierValidator::assertIdentifier($this->tablePrefix . self::TASKS_SUFFIX);
        [$whereSql, $params] = $this->buildWorkTimeScopeWhere($wtTable, '`task_id` = ?', [$taskId]);

        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(`duration_hours`), 0.0) AS `total` FROM `{$wtTable}` WHERE {$whereSql}"
        );
        $stmt->execute($params);
        $hours = round((float) $stmt->fetchColumn(), 2);

        if (SqlTableSchemaHelper::hasColumn($this->pdo, $tasksTable, 'actual_hours')) {
            $this->pdo->prepare("UPDATE `{$tasksTable}` SET `actual_hours` = :h WHERE `id` = :id")
                ->execute([':h' => $hours, ':id' => $taskId]);
        }

        return $hours;
    }

    public function rollupStageHours(int $stageId): float
    {
        $wtTable = SqlIdentifierValidator::assertIdentifier($this->tablePrefix . self::WORK_TIME_SUFFIX);
        $tasksTable = SqlIdentifierValidator::assertIdentifier($this->tablePrefix . self::TASKS_SUFFIX);
        $stagesTable = SqlIdentifierValidator::assertIdentifier($this->tablePrefix . self::STAGES_SUFFIX);

        $taskTotal = 0.0;
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $tasksTable, 'actual_hours')) {
            $accessWhere = SqlTableSchemaHelper::hasColumn($this->pdo, $tasksTable, 'special_access')
                ? ' AND `special_access` != 3'
                : '';
            $stmt = $this->pdo->prepare(
                "SELECT COALESCE(SUM(`actual_hours`), 0.0) AS `total`
                 FROM `{$tasksTable}`
                 WHERE `stage_id` = :stage_id{$accessWhere}"
            );
            $stmt->execute([':stage_id' => $stageId]);
            $taskTotal = (float) $stmt->fetchColumn();
        }

        [$whereSql, $params] = $this->buildWorkTimeScopeWhere(
            $wtTable,
            '`stage_id` = ? AND `task_id` IS NULL',
            [$stageId]
        );
        $directStmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(`duration_hours`), 0.0) AS `total` FROM `{$wtTable}` WHERE {$whereSql}"
        );
        $directStmt->execute($params);
        $total = round($taskTotal + (float) $directStmt->fetchColumn(), 2);

        if (SqlTableSchemaHelper::hasColumn($this->pdo, $stagesTable, 'actual_hours')) {
            $this->pdo->prepare("UPDATE `{$stagesTable}` SET `actual_hours` = :h WHERE `id` = :id")
                ->execute([':h' => $total, ':id' => $stageId]);
        }

        return $total;
    }

    public function rollupProjectHours(int $projectId): float
    {
        $wtTable = SqlIdentifierValidator::assertIdentifier($this->tablePrefix . self::WORK_TIME_SUFFIX);
        $projectsTable = SqlIdentifierValidator::assertIdentifier($this->tablePrefix . self::PROJECTS_SUFFIX);
        [$whereSql, $params] = $this->buildWorkTimeScopeWhere($wtTable, '`project_id` = ?', [$projectId]);

        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(`duration_hours`), 0.0) AS `total` FROM `{$wtTable}` WHERE {$whereSql}"
        );
        $stmt->execute($params);
        $hours = round((float) $stmt->fetchColumn(), 2);

        if (SqlTableSchemaHelper::hasColumn($this->pdo, $projectsTable, 'actual_hours')) {
            $this->pdo->prepare("UPDATE `{$projectsTable}` SET `actual_hours` = :h WHERE `id` = :id")
                ->execute([':h' => $hours, ':id' => $projectId]);
        }

        return $hours;
    }

    /**
     * @param list<mixed> $seedParams
     * @return array{0: string, 1: list<mixed>}
     */
    private function buildWorkTimeScopeWhere(string $wtTable, string $baseWhere, array $seedParams): array
    {
        $clauses = [$baseWhere];
        $params = $seedParams;

        if (SqlTableSchemaHelper::hasColumn($this->pdo, $wtTable, 'special_access')) {
            $clauses[] = '`special_access` != 3';
        }

        if (SqlTableSchemaHelper::hasColumn($this->pdo, $wtTable, 'status')) {
            $excluded = $this->picklistSemantics->getValuesByCategories(
                self::PICKLIST_WORK_TIME_STATUS,
                ['lost', 'cancelled']
            );
            if ($excluded !== []) {
                $ph = implode(', ', array_fill(0, count($excluded), '?'));
                $clauses[] = "`status` NOT IN ({$ph})";
                $params = array_merge($params, $excluded);
            }
        }

        return [implode(' AND ', $clauses), $params];
    }

    private static function resolveEffectivePrefix(
        PDO $pdo,
        ?TierPrefixResolver $prefixResolver,
        ?string $explicitPrefix
    ): string {
        $raw = trim((string) ($explicitPrefix ?? ''));
        $norm = $raw !== '' ? rtrim($raw, '_') . '_' : '';
        if ($norm !== '' && preg_match('/^[a-z]+_$/', $norm) === 1) {
            return $norm;
        }

        $resolved = ($prefixResolver ?? new TierPrefixResolver())->resolvePrefix();
        foreach (array_unique([$resolved, 'c_', 'h_', 'p_']) as $candidate) {
            if (SqlTableSchemaHelper::getTableColumns($pdo, $candidate . self::WORK_TIME_SUFFIX) !== []) {
                return $candidate;
            }
        }

        return $resolved;
    }
}
