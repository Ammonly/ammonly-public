<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Dashboard\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Repository\CoOwnerTableWriter;
use App\Core\Engine\Infrastructure\Metadata\SqlPicklistSemanticsRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Dashboard\Application\Service\Query\CalendarEventQueryBuilder;
use Exception;
use PDO;

/**
 * SQL persistence and query adapter for Dashboard calendar widgets and inline event actions.
 */
final readonly class SqlDashboardCalendarRepository
{
    private const string PICKLIST_CALENDAR_STATUS = 'calendar_status';

    private string $tablePrefix;
    private CalendarEventQueryBuilder $queryBuilder;

    public function __construct(
        ?string $tablePrefix = null,
        ?CalendarEventQueryBuilder $queryBuilder = null,
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolved);
        $this->queryBuilder = $queryBuilder ?? new CalendarEventQueryBuilder($this->tablePrefix);
    }

    /** @return array<int, array<string, mixed>> */
    public function fetchCurrentEvents(PDO $pdo, int $userId, int $limit): array
    {
        $calTable = $this->queryBuilder->resolveTableName($pdo, 'mod_calendar_records');
        $cols = $calTable !== null ? $this->queryBuilder->resolveCalendarColumnMap($pdo, $calTable) : null;
        $openStatuses = ($calTable !== null && $cols !== null)
            ? $this->resolveActiveOpenStatuses($pdo, $cols['status'])
            : [];
        if ($calTable === null || $cols === null || $openStatuses === []) {
            return [];
        }

        $quotedTable = SqlIdentifierValidator::quote($calTable);
        [$selectSql, $joinSql] = $this->queryBuilder->buildCalendarQueryParts($pdo, false);
        [$inSql, $statusParams] = self::buildPositionalIn($openStatuses);
        $sql = "SELECT {$selectSql}
                FROM {$quotedTable} cal
                {$joinSql}
                WHERE cal.`owner` = ?
                  AND cal.`special_access` = 1
                  AND cal.`{$cols['status']}` IN ({$inSql})
                  AND (cal.`{$cols['end']}` >= NOW()
                       OR (cal.`{$cols['end']}` IS NULL AND cal.`{$cols['start']}` >= CURDATE()))
                ORDER BY cal.`{$cols['start']}` ASC
                LIMIT ?";

        return $this->executeCalendarSelect($pdo, $sql, $userId, $statusParams, $limit, 'fetchCurrentEvents');
    }

    public function countCurrentEvents(PDO $pdo, int $userId): int
    {
        $calTable = $this->queryBuilder->resolveTableName($pdo, 'mod_calendar_records');
        $cols = $calTable !== null ? $this->queryBuilder->resolveCalendarColumnMap($pdo, $calTable) : null;
        $openStatuses = ($calTable !== null && $cols !== null)
            ? $this->resolveActiveOpenStatuses($pdo, $cols['status'])
            : [];
        if ($calTable === null || $cols === null || $openStatuses === []) {
            return 0;
        }
        $quotedTable = SqlIdentifierValidator::quote($calTable);
        [$inSql, $statusParams] = self::buildPositionalIn($openStatuses);
        $sql = "SELECT COUNT(`id`) FROM {$quotedTable} cal
                WHERE cal.`owner` = ? AND cal.`special_access` = 1 AND cal.`{$cols['status']}` IN ({$inSql})
                  AND (cal.`{$cols['end']}` >= NOW()
                       OR (cal.`{$cols['end']}` IS NULL AND cal.`{$cols['start']}` >= CURDATE()))";

        return $this->executeCalendarCount($pdo, $sql, $userId, $statusParams, 'countCurrentEvents');
    }

    /** @return array<int, array<string, mixed>> */
    public function fetchOverdueEvents(PDO $pdo, int $userId, int $limit): array
    {
        $calTable = $this->queryBuilder->resolveTableName($pdo, 'mod_calendar_records');
        $cols = $calTable !== null ? $this->queryBuilder->resolveCalendarColumnMap($pdo, $calTable) : null;
        [$condSql, $statusParams] = ($calTable !== null && $cols !== null)
            ? $this->buildOverdueCondition($pdo, $cols)
            : ['', []];
        if ($calTable === null || $cols === null || $condSql === '') {
            return [];
        }

        $quotedTable = SqlIdentifierValidator::quote($calTable);
        [$selectSql, $joinSql] = $this->queryBuilder->buildCalendarQueryParts($pdo, false);
        $sql = "SELECT {$selectSql}
                FROM {$quotedTable} cal
                {$joinSql}
                WHERE cal.`owner` = ? AND cal.`special_access` = 1 AND ({$condSql})
                ORDER BY cal.`{$cols['end']}` ASC
                LIMIT ?";

        return $this->executeCalendarSelect($pdo, $sql, $userId, $statusParams, $limit, 'fetchOverdueEvents');
    }

    public function countOverdueEvents(PDO $pdo, int $userId): int
    {
        $calTable = $this->queryBuilder->resolveTableName($pdo, 'mod_calendar_records');
        $cols = $calTable !== null ? $this->queryBuilder->resolveCalendarColumnMap($pdo, $calTable) : null;
        [$condSql, $statusParams] = ($calTable !== null && $cols !== null)
            ? $this->buildOverdueCondition($pdo, $cols)
            : ['', []];
        if ($calTable === null || $condSql === '') {
            return 0;
        }
        $quotedTable = SqlIdentifierValidator::quote($calTable);
        $sql = "SELECT COUNT(`id`) FROM {$quotedTable} cal
                WHERE cal.`owner` = ? AND cal.`special_access` = 1 AND ({$condSql})";

        return $this->executeCalendarCount($pdo, $sql, $userId, $statusParams, 'countOverdueEvents');
    }

    /** @return array<string, mixed>|null */
    public function fetchEventDetailsById(PDO $pdo, string $calTable, int $eventId): ?array
    {
        $sql = $this->queryBuilder->buildEventDetailsSql($pdo, $calTable);
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->bindValue(':id', $eventId, PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return null;
            }
            $row['process_name'] = trim((string) ($row['process_name'] ?? ''));
            $row['subprocess_name'] = trim((string) ($row['subprocess_name'] ?? ''));
            $attendees = $row['attendees'] ?? null;
            if (is_string($attendees) && $attendees !== '') {
                $decoded = json_decode($attendees, true);
                $row['attendees_parsed'] = is_array($decoded) ? $decoded : null;
            } else {
                $row['attendees_parsed'] = is_array($attendees) ? $attendees : null;
            }

            return $row;
        } catch (Exception $e) {
            error_log('[SqlDashboardCalendarRepository::fetchEventDetailsById] ' . $e->getMessage());

            return null;
        }
    }

    /** @return array<string, mixed>|null */
    public function fetchEventOwnershipRow(PDO $pdo, string $quotedTable, int $eventId): ?array
    {
        $rawTable = trim($quotedTable, '`');
        $row = (new RecordSecurityRowReader())->fetch($pdo, $rawTable, $eventId);

        return ($row !== null && (int) ($row['special_access'] ?? 1) === 1) ? $row : null;
    }

    public function updateEventStatusById(
        PDO $pdo,
        string $quotedTable,
        int $eventId,
        string $status,
        ?string $notEqualStatus = null
    ): bool {
        $extra = $notEqualStatus !== null ? ' AND `status` != :not_status' : '';
        $stmt = $pdo->prepare(
            "UPDATE {$quotedTable} SET `status` = :status, `updated_at` = NOW(6)
             WHERE `id` = :id AND `special_access` = 1{$extra}"
        );
        $stmt->bindValue(':status', $status, PDO::PARAM_STR);
        $stmt->bindValue(':id', $eventId, PDO::PARAM_INT);
        if ($notEqualStatus !== null) {
            $stmt->bindValue(':not_status', $notEqualStatus, PDO::PARAM_STR);
        }
        $stmt->execute();

        return $stmt->rowCount() === 1;
    }

    /** @return array<string, mixed>|null */
    public function fetchSourceEventForPostpone(PDO $pdo, string $quotedTable, int $eventId): ?array
    {
        $lock = ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) !== 'sqlite' ? ' FOR UPDATE' : '';
        $rawTable = trim($quotedTable, '`');
        $coSelect = (new CoOwnerSnapshotColumn())->selectOrNull($pdo, $rawTable, $quotedTable);
        $selectSql = "SELECT `sequence`, `subject`, `is_all_day`, `location`, `meeting_url`, `event_type`, "
            . "`c_isopaque`, `color`, `company_id`, `contact_id`, `related_party_ref`, `partner_id`, "
            . "`process_ref`, `project_id`, `contract_id`, `subprocess_ref`, `task_id`, `stage_id`, "
            . "`ticket_id`, `priority`, `description`, `reminder_minutes`, `reminders`, `attendees`, "
            . "`created_by`, `owner`, {$coSelect}, `special_access` "
            . "FROM {$quotedTable} WHERE `id` = :id AND `special_access` = 1 LIMIT 1{$lock}";
        $stmt = $pdo->prepare($selectSql);
        $stmt->bindValue(':id', $eventId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed>                              $original
     * @param array{start: string, end: string, status: string} $schedule
     */
    public function insertPostponedChildEvent(
        PDO $pdo,
        string $quotedTable,
        int $parentEventId,
        array $original,
        array $schedule,
        PermissionContext $context
    ): bool {
        $newUid = bin2hex(random_bytes(16)) . '@calendar.invalid';
        $actorId = $context->actorUserId > 0 ? $context->actorUserId : 1;
        $insertSql = "INSERT INTO {$quotedTable} (
            `c_uid`, `sequence`, `subject`, `start_date`, `end_date`, `is_all_day`, `location`, `meeting_url`,
            `event_type`, `status`, `c_isopaque`, `color`, `parent_id`, `company_id`, `contact_id`,
            `related_party_ref`, `partner_id`, `process_ref`, `project_id`, `contract_id`, `subprocess_ref`,
            `task_id`, `stage_id`, `ticket_id`, `priority`, `description`, `reminder_minutes`, `reminders`,
            `attendees`, `special_access`, `created_by`, `owner`, `created_at`, `updated_at`
        ) VALUES (
            :c_uid, :sequence, :subject, :start_date, :end_date, :is_all_day, :location, :meeting_url,
            :event_type, :status, :c_isopaque, :color, :parent_id, :company_id, :contact_id,
            :related_party_ref, :partner_id, :process_ref, :project_id, :contract_id, :subprocess_ref,
            :task_id, :stage_id, :ticket_id, :priority, :description, :reminder_minutes, :reminders,
            :attendees, 1, :created_by, :owner, NOW(6), NOW(6)
        )";

        $ins = $pdo->prepare($insertSql);
        $ins->bindValue(':c_uid', $newUid, PDO::PARAM_STR);
        $ins->bindValue(':sequence', ((int) ($original['sequence'] ?? 0)) + 1, PDO::PARAM_INT);
        $ins->bindValue(':subject', (string) ($original['subject'] ?? ''), PDO::PARAM_STR);
        $ins->bindValue(':start_date', $schedule['start'], PDO::PARAM_STR);
        $ins->bindValue(':end_date', $schedule['end'], PDO::PARAM_STR);
        $ins->bindValue(':is_all_day', (int) ($original['is_all_day'] ?? 0), PDO::PARAM_INT);
        $ins->bindValue(':location', $original['location'] ?? null, PDO::PARAM_STR);
        $ins->bindValue(':meeting_url', $original['meeting_url'] ?? null, PDO::PARAM_STR);
        $ins->bindValue(':event_type', (string) ($original['event_type'] ?? 'meeting'), PDO::PARAM_STR);
        $ins->bindValue(':status', $schedule['status'], PDO::PARAM_STR);
        $ins->bindValue(':c_isopaque', (int) ($original['c_isopaque'] ?? 1), PDO::PARAM_INT);
        $ins->bindValue(':color', (string) ($original['color'] ?? 'primary'), PDO::PARAM_STR);
        $ins->bindValue(':parent_id', $parentEventId, PDO::PARAM_INT);

        foreach (
            ['company_id', 'contact_id', 'partner_id', 'project_id', 'contract_id', 'task_id', 'stage_id', 'ticket_id']
            as $fkCol
        ) {
            $ins->bindValue(':' . $fkCol, !empty($original[$fkCol]) ? (int) $original[$fkCol] : null, PDO::PARAM_INT);
        }
        $ins->bindValue(':related_party_ref', $original['related_party_ref'] ?? null, PDO::PARAM_STR);
        $ins->bindValue(':process_ref', $original['process_ref'] ?? null, PDO::PARAM_STR);
        $ins->bindValue(':subprocess_ref', $original['subprocess_ref'] ?? null, PDO::PARAM_STR);
        $ins->bindValue(':priority', (string) ($original['priority'] ?? 'normal'), PDO::PARAM_STR);
        $ins->bindValue(':description', $original['description'] ?? null, PDO::PARAM_STR);
        $ins->bindValue(
            ':reminder_minutes',
            isset($original['reminder_minutes']) ? (int) $original['reminder_minutes'] : null,
            PDO::PARAM_INT
        );
        $ins->bindValue(':reminders', $original['reminders'] ?? null, PDO::PARAM_STR);
        $ins->bindValue(':attendees', $original['attendees'] ?? null, PDO::PARAM_STR);
        $ins->bindValue(':created_by', $actorId, PDO::PARAM_INT);
        $ins->bindValue(':owner', !empty($original['owner']) ? (int) $original['owner'] : $actorId, PDO::PARAM_INT);
        $ok = $ins->execute();
        if ($ok && !empty($original['co_owners'])) {
            (new CoOwnerTableWriter($pdo))->replaceForRecordsTable(
                trim($quotedTable, '`'),
                (int) $pdo->lastInsertId(),
                $original['co_owners']
            );
        }

        return $ok;
    }

    /**
     * @param list<string> $statusParams
     * @return array<int, array<string, mixed>>
     */
    private function executeCalendarSelect(
        PDO $pdo,
        string $sql,
        int $userId,
        array $statusParams,
        int $limit,
        string $op
    ): array {
        try {
            $stmt = $pdo->prepare($sql);
            $idx = 1;
            $stmt->bindValue($idx++, $userId, PDO::PARAM_INT);
            foreach ($statusParams as $st) {
                $stmt->bindValue($idx++, $st, PDO::PARAM_STR);
            }
            $stmt->bindValue($idx, max(1, $limit), PDO::PARAM_INT);
            $stmt->execute();

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log("[SqlDashboardCalendarRepository::{$op}] " . $e->getMessage());

            return [];
        }
    }

    /** @param list<string> $statusParams */
    private function executeCalendarCount(PDO $pdo, string $sql, int $userId, array $statusParams, string $op): int
    {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute(array_merge([$userId], $statusParams));

            return (int) $stmt->fetchColumn();
        } catch (Exception $e) {
            error_log("[SqlDashboardCalendarRepository::{$op}] " . $e->getMessage());

            return 0;
        }
    }

    /** @return list<string> */
    private function resolveActiveOpenStatuses(PDO $pdo, string $statusCol = 'status'): array
    {
        $sem = new SqlPicklistSemanticsRepository($pdo, $this->tablePrefix);
        $picklistName = $statusCol === 'status' ? self::PICKLIST_CALENDAR_STATUS : $statusCol;
        $open = $sem->getValuesByCategories($picklistName, ['open']);
        $overdueFlags = $sem->getValuesByMetaFlag($picklistName, 'is_overdue_flag', true);

        return array_values(array_diff($open, $overdueFlags));
    }

    /**
     * @param array{start: string, end: string, status: string} $cols
     * @return array{0: string, 1: list<string>}
     */
    private function buildOverdueCondition(PDO $pdo, array $cols): array
    {
        $sem = new SqlPicklistSemanticsRepository($pdo, $this->tablePrefix);
        $picklistName = $cols['status'] === 'status' ? self::PICKLIST_CALENDAR_STATUS : $cols['status'];
        $overdueFlags = $sem->getValuesByMetaFlag($picklistName, 'is_overdue_flag', true);
        $open = array_values(array_diff(
            $sem->getValuesByCategories($picklistName, ['open']),
            $overdueFlags
        ));

        $parts = [];
        $params = [];
        if ($overdueFlags !== []) {
            [$inOverdue, $ovParams] = self::buildPositionalIn($overdueFlags);
            $parts[] = "cal.`{$cols['status']}` IN ({$inOverdue})";
            $params = array_merge($params, $ovParams);
        }
        if ($open !== []) {
            [$inOpen, $opParams] = self::buildPositionalIn($open);
            $parts[] = "(cal.`{$cols['status']}` IN ({$inOpen}) AND cal.`{$cols['end']}` < NOW())";
            $params = array_merge($params, $opParams);
        }

        return [implode(' OR ', $parts), $params];
    }

    /**
     * @param list<string> $values
     * @return array{0: string, 1: list<string>}
     */
    private static function buildPositionalIn(array $values): array
    {
        return [implode(', ', array_fill(0, count($values), '?')), $values];
    }
}
