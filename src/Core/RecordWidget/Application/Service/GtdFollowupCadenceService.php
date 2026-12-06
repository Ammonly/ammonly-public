<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Orchestrates GTD Task Cadence on `calendar` (`#84`) strictly within the active tier:
 * verifies authenticated CBAC `canRecord('edit')` and `special_access = 1`, completes the activity,
 * logs an optional outcome summary on the linked record, and schedules the next follow-up with `company_id`.
 *
 * @package App\Core\RecordWidget\Application\Service
 */
final readonly class GtdFollowupCadenceService
{
    private const string DT_FMT = 'Y-m-d H:i:s';
    private const string MOD_CALENDAR = 'calendar';
    private const string COL_COMPANY_ID = 'company_id';
    private const string COL_SPECIAL_ACCESS = 'special_access';
    private const array REF_COLUMNS = ['process_ref', 'related_party_ref', 'subprocess_ref'];

    private string $defaultPrefix;
    private RecordMentionNoteService $noteService;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $defaultPrefix = null,
        ?RecordMentionNoteService $noteService = null,
        private ?PermissionGuard $guard = null,
    ) {
        $this->defaultPrefix = $this->resolveActivePrefix($defaultPrefix, false);
        $this->noteService = $noteService ?? new RecordMentionNoteService($pdo, $this->defaultPrefix, $guard);
    }

    /**
     * Fetches an active (`special_access = 1`) calendar event row from `{$prefix}mod_calendar_records`.
     *
     * @return array<string, mixed>|null
     */
    public function findCalendarEvent(int $eventId, ?string $tablePrefix = null): ?array
    {
        $prefix = $this->resolveActivePrefix($tablePrefix);
        $calTable = $this->resolveCalendarTable($prefix);
        if ($calTable === null || $this->pdo === null || $eventId <= 0) {
            return null;
        }

        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $calTable);
        $colSql = SqlTableSchemaHelper::buildSelectColumnsSql($this->pdo, $calTable);
        $saClause = isset($cols[self::COL_SPECIAL_ACCESS]) ? ' AND `special_access` = 1' : '';
        try {
            $stmt = $this->pdo->prepare(
                "SELECT {$colSql} FROM " . SqlIdentifierValidator::quote($calTable)
                . " WHERE `id` = :id{$saClause} LIMIT 1"
            );
            $stmt->execute([':id' => $eventId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log('[GtdFollowupCadenceService::findCalendarEvent] ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Extracts the first valid `(module, id)` polymorphic target referenced by a calendar row.
     *
     * @param array<string, mixed> $calendarEvent
     * @return array{module: string, id: int}|null
     */
    public function extractLinkedTarget(array $calendarEvent): ?array
    {
        foreach (self::REF_COLUMNS as $refCol) {
            $rawRef = trim((string) ($calendarEvent[$refCol] ?? ''));
            if (preg_match('/^([a-z0-9_]+):(\d+)$/', $rawRef, $m) === 1 && (int) $m[2] > 0) {
                return ['module' => $m[1], 'id' => (int) $m[2]];
            }
        }

        return null;
    }

    /**
     * Marks a calendar event completed, logs outcome note, and optionally schedules next GTD task.
     * Fails closed with `PermissionDeniedException` when `$context` is null/unauthenticated, `$guard` is absent,
     * or actor lacks `canRecord(..., 'edit')` (or `canAction(..., 'create', 'calendar')` for follow-ups).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null Null when active calendar event does not exist in active tier.
     */
    public function completeAndScheduleNext(
        int $eventId,
        array $payload,
        int $actorUserId,
        ?string $tablePrefix = null,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
    ): ?array {
        $activeGuard = $guard ?? $this->guard;
        if ($context === null || !$context->isAuthenticated() || $activeGuard === null) {
            throw PermissionDeniedException::superuserRequired(self::MOD_CALENDAR);
        }

        $prefix = $this->resolveActivePrefix($tablePrefix);
        $calTable = $this->resolveCalendarTable($prefix);
        $current = $calTable !== null ? $this->findCalendarEvent($eventId, $prefix) : null;
        if ($calTable === null || $current === null) {
            return null;
        }

        $this->assertCanMutateEvent($current, $eventId, $payload, $context, $activeGuard);
        $effectiveActorId = $context->getAuditActorUserId() > 0 ? $context->getAuditActorUserId() : $actorUserId;
        $nextEventId = $this->createFollowupIfRequested($calTable, $current, $payload, $effectiveActorId, $context);
        $this->markCompleted($calTable, $eventId);
        $outcomeNote = trim((string) ($payload['outcome_note'] ?? ''));
        $commentId = $outcomeNote !== ''
            ? $this->appendOutcomeNoteToLinkedRecord($current, $outcomeNote, $prefix, $context, $activeGuard)
            : 0;

        return [
            'completed_event_id' => $eventId,
            'outcome_comment_id' => $commentId,
            'followup_event_id'  => $nextEventId,
        ];
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $payload
     */
    private function assertCanMutateEvent(
        array $current,
        int $eventId,
        array $payload,
        PermissionContext $context,
        PermissionGuard $guard,
    ): void {
        $isLocked = (int) ($current['is_locked'] ?? 0) === 1;
        $canEdit = !$isLocked
            && $guard->canRecord($context, $current + ['module_name' => self::MOD_CALENDAR], 'edit');
        if (!$canEdit) {
            throw PermissionDeniedException::ownerRequired(self::MOD_CALENDAR, $eventId);
        }

        $requestsFollowup = ((int) ($payload['followup_offset_days'] ?? 0) > 0)
            || trim((string) ($payload['followup_start_date'] ?? '')) !== '';
        if ($requestsFollowup && !$guard->canAction($context, 'create', self::MOD_CALENDAR)) {
            throw PermissionDeniedException::superuserRequired(self::MOD_CALENDAR);
        }
    }

    private function markCompleted(string $calTable, int $eventId): void
    {
        if ($this->pdo === null) {
            return;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $calTable);
        $sets = ['`status` = :status'];
        $params = [':status' => 'completed', ':id' => $eventId];
        if (isset($cols['updated_at'])) {
            $sets[] = '`updated_at` = :now';
            $params[':now'] = gmdate(self::DT_FMT);
        }
        $saClause = isset($cols[self::COL_SPECIAL_ACCESS]) ? ' AND `special_access` = 1' : '';

        try {
            $stmt = $this->pdo->prepare(
                'UPDATE ' . SqlIdentifierValidator::quote($calTable)
                . ' SET ' . implode(', ', $sets) . " WHERE `id` = :id{$saClause}"
            );
            $stmt->execute($params);
        } catch (PDOException $e) {
            error_log('[GtdFollowupCadenceService::markCompleted] ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $current
     */
    private function appendOutcomeNoteToLinkedRecord(
        array $current,
        string $outcomeNote,
        string $prefix,
        PermissionContext $context,
        PermissionGuard $guard,
    ): int {
        $target = $this->extractLinkedTarget($current);
        if ($target === null) {
            return 0;
        }
        if (!$this->canAccessLinkedRecord($target['module'], $target['id'], $prefix, $context, $guard)) {
            return 0;
        }
        $res = $this->noteService->withGuard($guard)->postNoteWithMentions(
            $target['module'],
            $target['id'],
            $outcomeNote,
            $context,
            null,
            false,
            $prefix
        );

        return $res['comment_id'];
    }

    private function canAccessLinkedRecord(
        string $mod,
        int $recordId,
        string $prefix,
        PermissionContext $context,
        PermissionGuard $guard,
    ): bool {
        $table = $prefix . 'mod_' . $mod . '_records';
        if (
            $this->pdo === null
            || !SqlIdentifierValidator::isValid($table)
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $table) === []
        ) {
            return false;
        }
        $row = SqlTableSchemaHelper::fetchRecordById($this->pdo, $table, $recordId);
        if ($row === null || (int) ($row[self::COL_SPECIAL_ACCESS] ?? 0) !== 1) {
            return false;
        }

        return $guard->canRecord($context, $row + ['module_name' => $mod], 'read');
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $payload
     */
    private function createFollowupIfRequested(
        string $calTable,
        array $current,
        array $payload,
        int $actorUserId,
        PermissionContext $context,
    ): ?int {
        $offsetDays = isset($payload['followup_offset_days']) ? (int) $payload['followup_offset_days'] : 0;
        $explicitDate = trim((string) ($payload['followup_start_date'] ?? ''));
        if (($offsetDays <= 0 && $explicitDate === '') || $this->pdo === null) {
            return null;
        }

        $utc = new DateTimeZone('UTC');
        $now = new DateTimeImmutable('now', $utc);
        $parsedStart = $explicitDate !== ''
            ? $this->parseExplicitDateTime($explicitDate, $utc)
            : $now->modify('+' . min(365, $offsetDays) . ' days')->setTime(9, 0);
        $startDt = $parsedStart->format(self::DT_FMT);
        $endDt = $parsedStart->modify('+30 minutes')->format(self::DT_FMT);

        $baseSubject = trim((string) ($payload['followup_subject'] ?? ''));
        if ($baseSubject === '') {
            $baseSubject = 'Follow-up: ' . trim((string) ($current['subject'] ?? 'Activity'));
        }

        $companyId = isset($current[self::COL_COMPANY_ID]) && (int) $current[self::COL_COMPANY_ID] > 0
            ? (int) $current[self::COL_COMPANY_ID]
            : $context->actorCompanyId;

        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $calTable);
        $row = [
            'subject'              => mb_substr($baseSubject, 0, 255),
            'status'               => 'planned',
            'event_type'           => (string) ($payload['followup_type'] ?? $current['event_type'] ?? 'call'),
            'start_date'           => $startDt,
            'end_date'             => $endDt,
            'process_ref'          => $current['process_ref'] ?? null,
            'related_party_ref'    => $current['related_party_ref'] ?? null,
            'organizations'        => $current['organizations'] ?? null,
            self::COL_COMPANY_ID   => $companyId,
            'owner'                => (int) ($current['owner'] ?? $actorUserId),
            'created_by'           => $actorUserId,
            'created_at'           => $now->format(self::DT_FMT),
            self::COL_SPECIAL_ACCESS => 1,
        ];

        return $this->insertCalendarRow($calTable, $cols, $row);
    }

    /**
     * @param array<string, mixed> $cols
     * @param array<string, mixed> $row
     */
    private function insertCalendarRow(string $calTable, array $cols, array $row): ?int
    {
        $insertCols = array_values(array_filter(array_keys($row), static fn(string $c): bool => isset($cols[$c])));
        if ($insertCols === [] || $this->pdo === null) {
            return null;
        }
        $colSql = implode(
            ', ',
            array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $insertCols)
        );
        $phSql = implode(', ', array_map(static fn(string $c): string => ':' . $c, $insertCols));
        $params = [];
        foreach ($insertCols as $c) {
            $params[':' . $c] = $row[$c];
        }

        try {
            $insSql = 'INSERT INTO ' . SqlIdentifierValidator::quote($calTable) . " ({$colSql}) VALUES ({$phSql})";
            $stmt = $this->pdo->prepare($insSql);
            $stmt->execute($params);

            return (int) $this->pdo->lastInsertId();
        } catch (PDOException $e) {
            error_log('[GtdFollowupCadenceService::createFollowupIfRequested] ' . $e->getMessage());

            return null;
        }
    }

    private function parseExplicitDateTime(string $explicitDate, DateTimeZone $utc): DateTimeImmutable
    {
        try {
            return new DateTimeImmutable($explicitDate, $utc);
        } catch (Exception) {
            throw new InvalidArgumentException('Invalid followup_start_date format.');
        }
    }

    private function resolveCalendarTable(string $prefix): ?string
    {
        $tbl = $prefix . 'mod_calendar_records';
        if ($this->pdo === null || !SqlIdentifierValidator::isValid($tbl)) {
            return null;
        }

        return SqlTableSchemaHelper::getTableColumns($this->pdo, $tbl) !== [] ? $tbl : null;
    }

    private function resolveActivePrefix(?string $tablePrefix, bool $useDefault = true): string
    {
        $candidate = $tablePrefix !== null ? trim($tablePrefix) : '';
        if (TierRegistry::isValidPrefix((string) ($candidate))) {
            return $candidate;
        }
        if ($useDefault && TierRegistry::isValidPrefix((string) ($this->defaultPrefix))) {
            return $this->defaultPrefix;
        }
        $resolved = trim((new TierPrefixResolver())->resolvePrefix());

        return TierRegistry::isValidPrefix((string) ($resolved)) ? $resolved : AppTier::panel()->prefix();
    }
}
