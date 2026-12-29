<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\RecordWidget\Domain\Repository\RecordWidgetQueryRepositoryInterface;
use App\Core\RecordWidget\Infrastructure\Repository\SqlRecordWidgetQueryRepository;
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
    private ?PDO $pdo;
    private ?RecordWidgetQueryRepositoryInterface $queryRepository;

    public function __construct(
        PDO|RecordWidgetQueryRepositoryInterface|null $pdo = null,
        ?string $defaultPrefix = null,
        ?RecordMentionNoteService $noteService = null,
        private ?PermissionGuard $guard = null,
        ?RecordWidgetQueryRepositoryInterface $queryRepository = null,
    ) {
        $this->pdo = $pdo instanceof PDO ? $pdo : null;
        $this->queryRepository = $queryRepository ?? (
            $pdo instanceof PDO ? new SqlRecordWidgetQueryRepository($pdo) : $pdo
        );
        $this->defaultPrefix = TierPrefixResolver::explicitOrActive($defaultPrefix);
        $this->noteService = $noteService ?? new RecordMentionNoteService(
            $this->pdo,
            $this->defaultPrefix,
            $guard,
            queryRepository: $this->queryRepository
        );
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
        try {
            $row = (new RecordSecurityRowReader())->fetch($this->pdo, $calTable, $eventId, array_keys($cols));
            $isActive = !isset($cols[self::COL_SPECIAL_ACCESS])
                || (int) ($row[self::COL_SPECIAL_ACCESS] ?? 0) === 1;

            return ($row !== null && $isActive) ? $row : null;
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
        $this->queryRepository?->markCalendarEventCompleted($calTable, $eventId, gmdate(self::DT_FMT));
        $outcomeNote = trim((string) ($payload['outcome_note'] ?? ''));
        $commentId = $outcomeNote !== ''
            ? $this->appendOutcomeNoteToLinkedRecord($current, $outcomeNote, $prefix, $context, $activeGuard)
            : 0;
        (new \App\Core\RecordWidget\Application\Listener\RecordTimelineReadStampListener($this->pdo, $prefix))
            ->stampLinkedTargets(self::MOD_CALENDAR, $eventId, $current, $context, $prefix);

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
        $row = (new RecordSecurityRowReader())->fetch($this->pdo, $table, $recordId);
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
        $insertedId = $this->queryRepository?->insertSchemaAwareRow($calTable, $row, 'createFollowupIfRequested') ?? 0;

        return $insertedId > 0 ? $insertedId : null;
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

    private function resolveActivePrefix(?string $tablePrefix): string
    {
        $candidate = $tablePrefix !== null ? trim($tablePrefix) : '';

        return TierRegistry::isValidPrefix($candidate) ? $candidate : $this->defaultPrefix;
    }
}
