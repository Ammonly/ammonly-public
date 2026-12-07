<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dashboard\Application\Service\Query;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;

/**
 * Enterprise Query Builder for Calendar Event queries and relational joins.
 *
 * Enforces strict single-tier table resolution without cross-tier prefix probing.
 */
final class CalendarEventQueryBuilder implements ResettableCacheInterface
{
    /** @var array<string, bool> Per-connection table existence cache. */
    private static array $tableExistsCache = [];

    private readonly string $tablePrefix;

    public static function resetMemoryState(): void
    {
        self::$tableExistsCache = [];
    }

    public function __construct(
        ?string $tablePrefix = null,
        ?TierPrefixResolver $tierResolver = null
    ) {
        $resolved = $tablePrefix ?? ($tierResolver ?? new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolved);
    }

    /**
     * Checks if a database table exists in the target database.
     */
    public function tableExists(PDO $pdo, string $tableName): bool
    {
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return false;
        }
        $cacheKey = spl_object_id($pdo) . ':' . $tableName;
        if (isset(self::$tableExistsCache[$cacheKey])) {
            return true;
        }

        $exists = false;
        try {
            $exists = $this->probeTableExistence($pdo, $tableName);
            if ($exists) {
                self::$tableExistsCache[$cacheKey] = true;
            }
        } catch (Exception $e) {
            error_log('[CalendarEventQueryBuilder] tableExists check failed: ' . $e->getMessage());
        }

        return $exists;
    }

    private function probeTableExistence(PDO $pdo, string $tableName): bool
    {
        if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t");
            $stmt->execute([':t' => $tableName]);

            return $stmt->fetchColumn() !== false;
        }

        $stmt = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote($tableName));

        return $stmt !== false && $stmt->fetchColumn() !== false;
    }

    /**
     * Resolves table name strictly within the active tier prefix (zero cross-tier fallback probing).
     */
    public function resolveTableName(PDO $pdo, string $suffix): ?string
    {
        $safeSuffix = SqlIdentifierValidator::assertIdentifier($suffix);
        $candidate = SqlIdentifierValidator::assertIdentifier($this->tablePrefix . $safeSuffix);

        return $this->tableExists($pdo, $candidate) ? $candidate : null;
    }

    /**
     * Builds SELECT and JOIN clauses for calendar queries including company, process, and subprocess relations.
     *
     * @return array{0: string, 1: string} [selectSql, joinSql]
     */
    /** @return array{start: string, end: string, status: string} */
    public function resolveCalendarColumnMap(PDO $pdo, string $calTable): array
    {
        return [
            'start'  => SqlTableSchemaHelper::hasColumn($pdo, $calTable, 'start_date') ? 'start_date' : 'date_start',
            'end'    => SqlTableSchemaHelper::hasColumn($pdo, $calTable, 'end_date') ? 'end_date' : 'due_date',
            'status' => SqlTableSchemaHelper::hasColumn($pdo, $calTable, 'status') ? 'status' : 'activitystatus',
        ];
    }

    public function buildCalendarQueryParts(PDO $pdo, bool $includeAttendees = false): array
    {
        $resolvedCal = $this->resolveTableName($pdo, 'mod_calendar_records');
        $calTable    = $resolvedCal ?? ($this->tablePrefix . 'mod_calendar_records');
        $calCols     = $resolvedCal !== null ? SqlTableSchemaHelper::getTableColumns($pdo, $calTable) : null;
        $hasCol      = static fn(string $c): bool => $calCols !== null
            && ($calCols === [] || isset($calCols[strtolower($c)]));
        $colOrNull = static function (string $c, ?string $alt = null) use ($hasCol): string {
            if ($hasCol($c)) {
                return "cal.`{$c}`";
            }
            return ($alt !== null && $hasCol($alt)) ? "cal.`{$alt}` AS `{$c}`" : "NULL AS `{$c}`";
        };

        $selects = [
            'cal.`id`', 'cal.`subject`',
            $colOrNull('start_date', 'date_start'), $colOrNull('end_date', 'due_date'),
            $colOrNull('status', 'activitystatus'), $colOrNull('event_type', 'activitytype'),
            $colOrNull('priority', 'taskpriority'), $colOrNull('company_id'),
            $colOrNull('contact_id'), $colOrNull('project_id'), $colOrNull('contract_id'),
            $colOrNull('ticket_id'), $colOrNull('task_id'), $colOrNull('description'), $colOrNull('location'),
            $colOrNull('meeting_url'), 'cal.`owner`',
            (new CoOwnerSnapshotColumn())->selectOrNull($pdo, $calTable, '`cal`'),
            'cal.`created_by`',
            'cal.`special_access`',
            ...($includeAttendees ? [$colOrNull('attendees')] : []),
        ];

        $joins = [];
        $this->appendCompanyAndContactJoins($pdo, $hasCol, $selects, $joins);
        $this->appendProcessAndSubprocessJoins($pdo, $hasCol, $selects, $joins);

        return [
            implode(",\n                       ", $selects),
            implode("\n                ", $joins),
        ];
    }

    private const string LEFT_JOIN_PREFIX = 'LEFT JOIN ';

    /**
     * @param callable(string): bool $hasCol
     * @param list<string>           $selects
     * @param list<string>           $joins
     */
    private function appendCompanyAndContactJoins(PDO $pdo, callable $hasCol, array &$selects, array &$joins): void
    {
        $compTable = $hasCol('company_id') ? $this->resolveTableName($pdo, 'mod_companies_records') : null;
        if ($compTable !== null) {
            $quotedComp = SqlIdentifierValidator::quote($compTable);
            $selects[] = 'comp.`name` AS `company_name`';
            $joins[] = self::LEFT_JOIN_PREFIX . "{$quotedComp} comp ON comp.`id` = cal.`company_id`";
        } else {
            $selects[] = 'NULL AS `company_name`';
        }

        $contTable = $hasCol('contact_id') ? $this->resolveTableName($pdo, 'mod_contacts_records') : null;
        if ($contTable !== null) {
            $quotedCont = SqlIdentifierValidator::quote($contTable);
            $fCol = SqlTableSchemaHelper::hasColumn($pdo, $contTable, 'first_name') ? 'first_name' : 'firstname';
            $lCol = SqlTableSchemaHelper::hasColumn($pdo, $contTable, 'last_name') ? 'last_name' : 'lastname';
            $selects[] = "CONCAT_WS(' ', cont.`{$fCol}`, cont.`{$lCol}`) AS `contact_name`";
            $joins[] = self::LEFT_JOIN_PREFIX . "{$quotedCont} cont ON cont.`id` = cal.`contact_id`";
        } else {
            $selects[] = 'NULL AS `contact_name`';
        }
    }

    /**
     * @param callable(string): bool $hasCol
     * @param list<string>           $selects
     * @param list<string>           $joins
     */
    private function appendProcessAndSubprocessJoins(PDO $pdo, callable $hasCol, array &$selects, array &$joins): void
    {
        $procSpecs = [
            ['project_id', 'mod_projects_records', 'proj', 'project_name'],
            ['contract_id', 'mod_contracts_records', 'ctr', 'contract_name'],
        ];
        $procExprs = $this->collectLookupJoins($pdo, $hasCol, $procSpecs, ['process_ref', 'process'], $joins);
        $selects[] = $this->formatCoalesceAlias($procExprs, 'process_name');

        $subExprs = [];
        $tckTable = $hasCol('ticket_id') ? $this->resolveTableName($pdo, 'mod_tickets_records') : null;
        if ($tckTable !== null) {
            $tSubj = SqlTableSchemaHelper::hasColumn($pdo, $tckTable, 'subject') ? 'subject' : 'ticket_title';
            $subExprs[] = "tck.`{$tSubj}`";
            $joins[] = self::LEFT_JOIN_PREFIX . SqlIdentifierValidator::quote($tckTable)
                . ' tck ON tck.`id` = cal.`ticket_id`';
        }
        $subSpecs = [
            ['task_id', 'mod_project_tasks_records', 'tsk', 'task_name'],
            ['stage_id', 'mod_project_stages_records', 'stg', 'stage_name'],
        ];
        array_push(
            $subExprs,
            ...$this->collectLookupJoins($pdo, $hasCol, $subSpecs, ['subprocess_ref', 'subprocess'], $joins)
        );
        $selects[] = $this->formatCoalesceAlias($subExprs, 'subprocess_name');
    }

    /**
     * @param callable(string): bool                      $hasCol
     * @param list<array{0:string,1:string,2:string,3:string}> $specs
     * @param list<string>                                $fallbackCols
     * @param list<string>                                $joins
     * @return list<string>
     */
    private function collectLookupJoins(
        PDO $pdo,
        callable $hasCol,
        array $specs,
        array $fallbackCols,
        array &$joins,
    ): array {
        $exprs = [];
        foreach ($specs as [$fk, $sfx, $al, $col]) {
            $tbl = $hasCol($fk) ? $this->resolveTableName($pdo, $sfx) : null;
            if ($tbl !== null) {
                $exprs[] = "{$al}.`{$col}`";
                $joins[] = self::LEFT_JOIN_PREFIX . SqlIdentifierValidator::quote($tbl)
                    . " {$al} ON {$al}.`id` = cal.`{$fk}`";
            }
        }
        foreach ($fallbackCols as $refCol) {
            if ($hasCol($refCol)) {
                $exprs[] = "cal.`{$refCol}`";
                break;
            }
        }

        return $exprs;
    }

    /** @param list<string> $exprs */
    private function formatCoalesceAlias(array $exprs, string $alias): string
    {
        return $exprs !== []
            ? 'COALESCE(' . implode(', ', $exprs) . ", '') AS `{$alias}`"
            : "'' AS `{$alias}`";
    }

    /**
     * Builds full SQL statement for fetching single event modal details.
     */
    public function buildEventDetailsSql(PDO $pdo, string $calTable): string
    {
        $quotedCal = SqlIdentifierValidator::quote($calTable);
        [$selectSql, $joinSql] = $this->buildCalendarQueryParts($pdo, true);

        return "SELECT {$selectSql}
                FROM   {$quotedCal} cal
                {$joinSql}
                WHERE  cal.`id` = :id
                  AND  cal.`special_access` = 1
                LIMIT  1";
    }
}
