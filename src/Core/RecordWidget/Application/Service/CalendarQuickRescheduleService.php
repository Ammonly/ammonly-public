<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\RecordWidget\Application\Listener\RecordTimelineReadStampListener;
use App\Core\RecordWidget\Domain\Repository\RecordTimelineReadRepositoryInterface;
use App\Core\RecordWidget\Infrastructure\Repository\SqlRecordTimelineReadRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;

/**
 * Reschedules an active `calendar` (`#84`) activity from the 360° Timeline, enforcing
 * authenticated CBAC (`canAction('edit', 'calendar')` + BOLA `canRecord('edit')`),
 * `special_access = 1`, `is_locked = 0`, valid start/end bounds, optional reschedule note,
 * and automatic read-watermark stamping on linked parent records.
 */
final readonly class CalendarQuickRescheduleService
{
    private const string DT_FMT = 'Y-m-d H:i:s';
    private const string MOD_CALENDAR = 'calendar';

    private string $defaultPrefix;
    private GtdFollowupCadenceService $cadenceService;
    private RecordMentionNoteService $noteService;
    private RecordTimelineReadRepositoryInterface $readRepository;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $defaultPrefix = null,
        private ?PermissionGuard $guard = null,
        ?GtdFollowupCadenceService $cadenceService = null,
        ?RecordMentionNoteService $noteService = null,
        ?RecordTimelineReadRepositoryInterface $readRepository = null,
    ) {
        $this->defaultPrefix = TierPrefixResolver::explicitOrActive($defaultPrefix);
        $this->noteService = $noteService ?? new RecordMentionNoteService($pdo, $this->defaultPrefix, $guard);
        $this->cadenceService = $cadenceService
            ?? new GtdFollowupCadenceService($pdo, $this->defaultPrefix, $this->noteService, $guard);
        $this->readRepository = $readRepository ?? new SqlRecordTimelineReadRepository($pdo);
    }

    /**
     * @return array{
     *     event_id: int,
     *     start_date: string,
     *     end_date: string,
     *     note_comment_id: int
     * }|null
     */
    public function rescheduleEvent(
        int $eventId,
        string $startDateRaw,
        ?string $endDateRaw,
        string $reasonNote,
        PermissionContext $context,
        ?string $tablePrefix = null,
        ?PermissionGuard $guard = null,
    ): ?array {
        $activeGuard = $guard ?? $this->guard;
        if (!$context->isAuthenticated() || $activeGuard === null) {
            throw PermissionDeniedException::superuserRequired(self::MOD_CALENDAR);
        }

        $prefix = $this->resolvePrefix($tablePrefix);
        $calTable = $prefix . 'mod_calendar_records';
        $current = $this->cadenceService->findCalendarEvent($eventId, $prefix);
        if ($this->pdo === null || $current === null || !SqlIdentifierValidator::isValid($calTable)) {
            return null;
        }

        $isLocked = (int) ($current['is_locked'] ?? 0) === 1;
        if (
            $isLocked
            || !$activeGuard->canAction($context, 'edit', self::MOD_CALENDAR)
            || !$activeGuard->canRecord($context, $current + ['module_name' => self::MOD_CALENDAR], 'edit')
        ) {
            throw PermissionDeniedException::ownerRequired(self::MOD_CALENDAR, $eventId);
        }

        [$startFmt, $endFmt] = $this->resolveNormalizedBounds($startDateRaw, $endDateRaw, $current);
        $this->readRepository->updateCalendarEventDates($calTable, $eventId, $startFmt, $endFmt);

        $noteId = 0;
        $cleanReason = trim($reasonNote);
        if ($cleanReason !== '' && $activeGuard->canAction($context, 'create', 'comments')) {
            $noteId = $this->postRescheduleNote($current, $cleanReason, $prefix, $context, $activeGuard);
        }

        (new RecordTimelineReadStampListener($this->pdo, $prefix))
            ->stampLinkedTargets(self::MOD_CALENDAR, $eventId, $current, $context, $prefix);

        return [
            'event_id'        => $eventId,
            'start_date'      => $startFmt,
            'end_date'        => $endFmt,
            'note_comment_id' => $noteId,
        ];
    }

    /**
     * @param array<string, mixed> $current
     * @return array{0: string, 1: string}
     */
    private function resolveNormalizedBounds(string $startRaw, ?string $endRaw, array $current): array
    {
        $utc = new DateTimeZone('UTC');
        $startDt = $this->parseDateTime($startRaw, $utc);
        if ($startDt === null) {
            throw new InvalidArgumentException('Invalid start_date format.');
        }

        $trimmedEnd = trim((string) $endRaw);
        if ($trimmedEnd !== '') {
            $endDt = $this->parseDateTime($trimmedEnd, $utc);
            if ($endDt === null || $endDt < $startDt) {
                throw new InvalidArgumentException('end_date must be greater than or equal to start_date.');
            }
            return [$startDt->format(self::DT_FMT), $endDt->format(self::DT_FMT)];
        }

        $origStart = $this->parseDateTime((string) ($current['start_date'] ?? ''), $utc);
        $origEnd = $this->parseDateTime((string) ($current['end_date'] ?? ''), $utc);
        $durationSec = ($origStart !== null && $origEnd !== null && $origEnd > $origStart)
            ? ($origEnd->getTimestamp() - $origStart->getTimestamp())
            : 1800;
        $computedEnd = $startDt->modify('+' . max(900, min(86400 * 14, $durationSec)) . ' seconds');

        return [$startDt->format(self::DT_FMT), $computedEnd->format(self::DT_FMT)];
    }

    /**
     * @param array<string, mixed> $current
     */
    private function postRescheduleNote(
        array $current,
        string $cleanReason,
        string $prefix,
        PermissionContext $context,
        PermissionGuard $guard,
    ): int {
        $target = $this->cadenceService->extractLinkedTarget($current);
        if ($target === null || $this->pdo === null) {
            return 0;
        }
        $table = $prefix . 'mod_' . $target['module'] . '_records';
        $row = (SqlIdentifierValidator::isValid($table) && SqlTableSchemaHelper::tableExists($this->pdo, $table))
            ? (new RecordSecurityRowReader())->fetch($this->pdo, $table, $target['id'])
            : null;
        if ($row === null || (int) ($row['special_access'] ?? 0) !== 1
            || !$guard->canRecord($context, $row + ['module_name' => $target['module']], 'read')) {
            return 0;
        }

        $res = $this->noteService->withGuard($guard)->postNoteWithMentions(
            $target['module'],
            $target['id'],
            $cleanReason,
            $context,
            null,
            false,
            $prefix
        );

        return $res['comment_id'];
    }

    private function parseDateTime(string $raw, DateTimeZone $utc): ?DateTimeImmutable
    {
        $clean = trim($raw);
        if ($clean === '') {
            return null;
        }
        $ts = strtotime($clean . ' UTC');

        return $ts !== false ? (new DateTimeImmutable('@' . $ts))->setTimezone($utc) : null;
    }

    private function resolvePrefix(?string $candidate): string
    {
        $trimmed = $candidate !== null ? trim($candidate) : '';

        return TierRegistry::isValidPrefix($trimmed) ? $trimmed : $this->defaultPrefix;
    }
}
