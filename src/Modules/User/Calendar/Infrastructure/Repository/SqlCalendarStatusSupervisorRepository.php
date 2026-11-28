<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Calendar\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Metadata\SqlPicklistSemanticsRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Shared\Utils\JsonArrayHelper;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * SQL repository for `CalendarStatusSupervisorTask`, resolving `#19 calendar_status` semantics
 * and optional `#65 Workflows` overrides without raw SQL in the Application layer.
 *
 * @package App\Modules\Calendar\Infrastructure\Repository
 */
final readonly class SqlCalendarStatusSupervisorRepository
{
    private const string PICKLIST_CALENDAR_STATUS = 'calendar_status';
    private const string DEFAULT_STATUS_FIELD = 'status';
    private const string STATUS_IN_PROGRESS = 'in_progress';
    private const string STATUS_PLANNED = 'planned';
    private const string STATUS_OVERDUE = 'overdue';

    /** @var list<string> */
    private const array ALLOWED_STATUS_FIELDS = [
        self::DEFAULT_STATUS_FIELD,
        'event_status',
    ];

    public function __construct(
        private PDO $pdo
    ) {
    }

    public function tableExists(string $tableName): bool
    {
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return false;
        }
        $exists = false;
        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $this->pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t");
                $stmt->execute([':t' => $tableName]);
                $exists = $stmt->fetchColumn() !== false;
            } else {
                $stmt = $this->pdo->query('SHOW TABLES LIKE ' . $this->pdo->quote($tableName));
                $exists = $stmt !== false && $stmt->fetchColumn() !== false;
            }
        } catch (Exception $e) {
            error_log('[SqlCalendarStatusSupervisorRepository] tableExists failed: ' . $e->getMessage());
        }

        return $exists;
    }

    /**
     * @return array{
     *   enabled: bool,
     *   status_field: string,
     *   planned_statuses: list<string>,
     *   in_progress_status: string,
     *   overdue_status: string,
     *   open_non_overdue_statuses: list<string>
     * }
     */
    public function resolveLifecycleConfig(string $tablePrefix): array
    {
        $semantics = new SqlPicklistSemanticsRepository($this->pdo, $tablePrefix);
        $options = $semantics->getOptionsSemantics(self::PICKLIST_CALENDAR_STATUS);

        $overdueStatus = self::STATUS_OVERDUE;
        $openNonOverdue = [];
        foreach ($options as $val => $opt) {
            $isOverdue = (bool) ($opt['meta']['is_overdue_flag'] ?? false);
            if ($isOverdue) {
                $overdueStatus = (string) $val;
                continue;
            }
            if (strtolower((string) ($opt['stage_category'] ?? '')) === 'open') {
                $openNonOverdue[] = (string) $val;
            }
        }
        if ($openNonOverdue === []) {
            $openNonOverdue = [self::STATUS_PLANNED, self::STATUS_IN_PROGRESS];
        }

        $inProgress = in_array(self::STATUS_IN_PROGRESS, $openNonOverdue, true)
            ? self::STATUS_IN_PROGRESS
            : ($openNonOverdue[1] ?? $openNonOverdue[0]);
        $planned = array_values(array_filter(
            $openNonOverdue,
            static fn(string $s): bool => $s !== $inProgress
        ));
        if ($planned === []) {
            $planned = [self::STATUS_PLANNED];
        }

        $wfOverrides = $this->readCalendarWorkflowOverrides($tablePrefix);
        $calendarTable = $tablePrefix . 'mod_calendar_records';
        $statusField = $this->resolveValidatedStatusField(
            $calendarTable,
            $wfOverrides['status_field'] ?? self::DEFAULT_STATUS_FIELD
        );

        return [
            'enabled'                   => $wfOverrides['enabled'],
            'status_field'              => $statusField,
            'planned_statuses'          => $planned,
            'in_progress_status'        => $wfOverrides['in_progress_status'] ?? $inProgress,
            'overdue_status'            => $wfOverrides['overdue_status'] ?? $overdueStatus,
            'open_non_overdue_statuses' => $openNonOverdue,
        ];
    }

    /**
     * @param list<string> $plannedStatuses
     */
    public function transitionToInProgress(
        string $tableName,
        string $statusField,
        string $nowStr,
        array $plannedStatuses,
        string $inProgressStatus
    ): int {
        if ($plannedStatuses === []) {
            return 0;
        }
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $safeField = $this->assertSafeStatusField($tableName, $statusField);
        [$inClause, $params] = $this->buildBoundInList($plannedStatuses, 'pln');
        $params[':in_progress'] = $inProgressStatus;
        $params[':now_start'] = $nowStr;
        $params[':now_end'] = $nowStr;

        $stmt = $this->pdo->prepare(
            "UPDATE {$safeTable} SET {$safeField} = :in_progress "
            . "WHERE {$safeField} IN ({$inClause}) "
            . 'AND `start_date` <= :now_start AND `end_date` > :now_end AND `special_access` = 1'
        );
        $stmt->execute($params);

        return $stmt->rowCount();
    }

    /**
     * @param list<string> $openStatuses
     */
    public function transitionToOverdue(
        string $tableName,
        string $statusField,
        string $nowStr,
        array $openStatuses,
        string $overdueStatus
    ): int {
        if ($openStatuses === []) {
            return 0;
        }
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $safeField = $this->assertSafeStatusField($tableName, $statusField);
        [$inClause, $params] = $this->buildBoundInList($openStatuses, 'opn');
        $params[':overdue'] = $overdueStatus;
        $params[':now'] = $nowStr;

        $stmt = $this->pdo->prepare(
            "UPDATE {$safeTable} SET {$safeField} = :overdue "
            . "WHERE {$safeField} IN ({$inClause}) AND `end_date` <= :now AND `special_access` = 1"
        );
        $stmt->execute($params);

        return $stmt->rowCount();
    }

    private function resolveValidatedStatusField(string $calendarTable, string $candidate): string
    {
        if (!in_array($candidate, self::ALLOWED_STATUS_FIELDS, true)) {
            error_log(
                sprintf('[SqlCalendarStatusSupervisorRepository] Rejected disallowed status_field "%s".', $candidate)
            );

            return self::DEFAULT_STATUS_FIELD;
        }

        if (
            SqlIdentifierValidator::isValid($calendarTable)
            && $this->tableExists($calendarTable)
            && !SqlTableSchemaHelper::hasColumn($this->pdo, $calendarTable, $candidate)
        ) {
            error_log(
                sprintf(
                    '[SqlCalendarStatusSupervisorRepository] Column "%s" missing on "%s"; falling back to status.',
                    $candidate,
                    $calendarTable
                )
            );

            return self::DEFAULT_STATUS_FIELD;
        }

        return $candidate;
    }

    private function assertSafeStatusField(string $tableName, string $statusField): string
    {
        $validField = SqlIdentifierValidator::assertWhitelisted($statusField, self::ALLOWED_STATUS_FIELDS);
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, $validField)) {
            throw new InvalidArgumentException(
                sprintf('Unknown calendar status column "%s" on table "%s".', $validField, $tableName)
            );
        }

        return SqlIdentifierValidator::quote($validField);
    }

    /**
     * @param list<string> $values
     * @return array{0: string, 1: array<string, string>}
     */
    private function buildBoundInList(array $values, string $prefix): array
    {
        $placeholders = [];
        $params = [];
        foreach (array_values($values) as $idx => $val) {
            $key = ':' . $prefix . $idx;
            $placeholders[] = $key;
            $params[$key] = $val;
        }

        return [implode(', ', $placeholders), $params];
    }

    /**
     * @return array{
     *   enabled: bool,
     *   status_field?: string,
     *   in_progress_status?: string,
     *   overdue_status?: string
     * }
     */
    private function readCalendarWorkflowOverrides(string $tablePrefix): array
    {
        $wfTable = $tablePrefix . 'mod_workflows_records';
        $cols = (SqlModuleCatalogReader::isRealDriver($this->pdo) && SqlIdentifierValidator::isValid($wfTable))
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $wfTable)
            : [];
        if (!isset($cols['target_module'], $cols[self::DEFAULT_STATUS_FIELD])) {
            return ['enabled' => true];
        }

        $result = ['enabled' => true];
        try {
            $sel = [SqlIdentifierValidator::quote(self::DEFAULT_STATUS_FIELD)];
            foreach (['special_access', 'trigger_type', 'compiled_flow', 'graph_data'] as $opt) {
                if (isset($cols[$opt])) {
                    $sel[] = SqlIdentifierValidator::quote($opt);
                }
            }
            $safeWf = SqlIdentifierValidator::quote($wfTable);
            $stmt = $this->pdo->prepare(
                'SELECT ' . implode(', ', $sel)
                . " FROM {$safeWf} WHERE `target_module` = 'calendar'"
                . (isset($cols['trigger_type']) ? " AND `trigger_type` = 'scheduled'" : '')
                . ' ORDER BY `id` ASC'
            );
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($rows !== []) {
                $result = $this->resolveActiveCalendarWorkflowResult($rows);
            }
        } catch (Exception $e) {
            error_log('[SqlCalendarStatusSupervisorRepository] workflow lookup failed: ' . $e->getMessage());
        }

        return $result;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{
     *   enabled: bool,
     *   status_field?: string,
     *   in_progress_status?: string,
     *   overdue_status?: string
     * }
     */
    private function resolveActiveCalendarWorkflowResult(array $rows): array
    {
        foreach ($rows as $row) {
            $isActive = strtolower((string) ($row[self::DEFAULT_STATUS_FIELD] ?? '')) === 'active'
                && ((int) ($row['special_access'] ?? 1)) === 1;
            if ($isActive) {
                return ['enabled' => true] + $this->extractNodeOverrides($row);
            }
        }

        return ['enabled' => false];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{status_field?: string, in_progress_status?: string, overdue_status?: string}
     */
    private function extractNodeOverrides(array $row): array
    {
        $compiled = JsonArrayHelper::decode((string) ($row['compiled_flow'] ?? '{}'));
        $nodes = is_array($compiled['nodes'] ?? null) ? $compiled['nodes'] : [];
        $overrides = [];
        foreach ($nodes as $node) {
            $params = is_array($node['parameters'] ?? null) ? $node['parameters'] : [];
            $stageField = trim((string) ($params['stage_field'] ?? $params['status_field'] ?? ''));
            if ($stageField !== '' && SqlIdentifierValidator::isValid($stageField)) {
                $overrides['status_field'] = $stageField;
            }
            $inProg = trim((string) ($params['in_progress_status'] ?? ''));
            if ($inProg !== '') {
                $overrides['in_progress_status'] = $inProg;
            }
            $overdue = trim((string) ($params['overdue_status'] ?? $params['target_status'] ?? ''));
            if ($overdue !== '') {
                $overrides['overdue_status'] = $overdue;
            }
        }

        return $overrides;
    }
}
