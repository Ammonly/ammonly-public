<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dashboard\Application\Service\Query;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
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
    public function buildCalendarQueryParts(PDO $pdo, bool $includeAttendees = false): array
    {
        $compTable = $this->resolveTableName($pdo, 'mod_companies_records');
        $contTable = $this->resolveTableName($pdo, 'mod_contacts_records');
        $projTable = $this->resolveTableName($pdo, 'mod_projects_records');
        $ctrTable  = $this->resolveTableName($pdo, 'mod_contracts_records');
        $tckTable  = $this->resolveTableName($pdo, 'mod_tickets_records');
        $tskTable  = $this->resolveTableName($pdo, 'mod_project_tasks_records');
        $stgTable  = $this->resolveTableName($pdo, 'mod_project_stages_records');

        $selects = [
            'cal.`id`', 'cal.`subject`', 'cal.`start_date`', 'cal.`end_date`',
            'cal.`status`', 'cal.`event_type`', 'cal.`priority`', 'cal.`company_id`',
            'cal.`contact_id`', 'cal.`project_id`', 'cal.`contract_id`',
            'cal.`ticket_id`', 'cal.`task_id`', 'cal.`description`', 'cal.`location`',
            'cal.`meeting_url`', 'cal.`owner`', 'cal.`co_owners`', 'cal.`created_by`',
            'cal.`special_access`',
        ];

        if ($includeAttendees) {
            $selects[] = 'cal.`attendees`';
        }

        $joins = [];
        if ($compTable !== null) {
            $quotedComp = SqlIdentifierValidator::quote($compTable);
            $selects[] = 'comp.`name` AS `company_name`';
            $joins[] = "LEFT JOIN {$quotedComp} comp ON comp.`id` = cal.`company_id`";
        } else {
            $selects[] = 'NULL AS `company_name`';
        }

        if ($contTable !== null) {
            $quotedCont = SqlIdentifierValidator::quote($contTable);
            $selects[] = "CONCAT_WS(' ', cont.`first_name`, cont.`last_name`) AS `contact_name`";
            $joins[] = "LEFT JOIN {$quotedCont} cont ON cont.`id` = cal.`contact_id`";
        } else {
            $selects[] = 'NULL AS `contact_name`';
        }

        $processExprs = [];
        if ($projTable !== null) {
            $quotedProj = SqlIdentifierValidator::quote($projTable);
            $processExprs[] = 'proj.`project_name`';
            $joins[] = "LEFT JOIN {$quotedProj} proj ON proj.`id` = cal.`project_id`";
        }
        if ($ctrTable !== null) {
            $quotedCtr = SqlIdentifierValidator::quote($ctrTable);
            $processExprs[] = 'ctr.`contract_name`';
            $joins[] = "LEFT JOIN {$quotedCtr} ctr ON ctr.`id` = cal.`contract_id`";
        }
        $processExprs[] = 'cal.`process_ref`';
        $selects[] = 'COALESCE(' . implode(', ', $processExprs) . ", '') AS `process_name`";

        $subprocessExprs = [];
        if ($tckTable !== null) {
            $quotedTck = SqlIdentifierValidator::quote($tckTable);
            $subprocessExprs[] = 'tck.`subject`';
            $joins[] = "LEFT JOIN {$quotedTck} tck ON tck.`id` = cal.`ticket_id`";
        }
        if ($tskTable !== null) {
            $quotedTsk = SqlIdentifierValidator::quote($tskTable);
            $subprocessExprs[] = 'tsk.`task_name`';
            $joins[] = "LEFT JOIN {$quotedTsk} tsk ON tsk.`id` = cal.`task_id`";
        }
        if ($stgTable !== null) {
            $quotedStg = SqlIdentifierValidator::quote($stgTable);
            $subprocessExprs[] = 'stg.`stage_name`';
            $joins[] = "LEFT JOIN {$quotedStg} stg ON stg.`id` = cal.`stage_id`";
        }
        $subprocessExprs[] = 'cal.`subprocess_ref`';
        $selects[] = 'COALESCE(' . implode(', ', $subprocessExprs) . ", '') AS `subprocess_name`";

        return [
            implode(",\n                       ", $selects),
            implode("\n                ", $joins),
        ];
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
