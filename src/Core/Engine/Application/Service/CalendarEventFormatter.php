<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Handles formatting of calendar event entities and resolution of calendar user scoping.
 */
final readonly class CalendarEventFormatter
{
    /**
     * Resolves effective user IDs for calendar event scoping.
     *
     * @param bool              $applyOwner Whether owner scope is enforced.
     * @param PermissionContext $context    Security context.
     * @param string|null       $userId     Requested user ID or 'all'.
     * @return list<int>
     */
    public function resolveCalendarEffectiveUserIds(
        bool $applyOwner,
        PermissionContext $context,
        ?string $userId
    ): array {
        if ($applyOwner) {
            return [(int) $context->actorUserId];
        }

        $rawUserId = ($userId === null || $userId === '')
            ? (string) $context->actorUserId
            : $userId;

        return $this->parseCalendarUserIds($rawUserId);
    }

    /**
     * @return list<int>
     */
    public function parseCalendarUserIds(string $rawUserId): array
    {
        if ($rawUserId === 'all') {
            return [];
        }

        if ($rawUserId === 'none' || $rawUserId === '0') {
            return [0];
        }

        $parts = explode(',', $rawUserId);
        $effectiveUserIds = [];
        foreach ($parts as $p) {
            $trimmed = trim($p);
            if (is_numeric($trimmed) && (int) $trimmed > 0) {
                $effectiveUserIds[] = (int) $trimmed;
            }
        }

        return $effectiveUserIds;
    }

    /**
     * Appends calendar owner scoping to the SQL where clause.
     *
     * @param string               $tableAlias       Table alias.
     * @param list<int>            $effectiveUserIds User IDs to scope by.
     * @param string               $where            Target WHERE SQL clause.
     * @param array<string, mixed> $params           Target query parameters.
     */
    public function applyCalendarOwnerScope(
        string $tableAlias,
        array $effectiveUserIds,
        string &$where,
        array &$params
    ): void {
        $safeAlias = SqlIdentifierValidator::quote($tableAlias);
        if (count($effectiveUserIds) === 1) {
            $where .= " AND ({$safeAlias}.`owner` = :calendar_user_id)";
            $params[':calendar_user_id'] = $effectiveUserIds[0];

            return;
        }

        if (count($effectiveUserIds) > 1) {
            $inPlaceholders = [];
            foreach ($effectiveUserIds as $idx => $uid) {
                $ph = ':cal_user_' . $idx;
                $inPlaceholders[] = $ph;
                $params[$ph] = $uid;
            }
            $where .= " AND ({$safeAlias}.`owner` IN (" . implode(', ', $inPlaceholders) . '))';
        }
    }

    /**
     * Formats database record into an EventCalendar structure, honoring field-level read permissions when supplied.
     *
     * @param array<string, mixed>   $rec        Raw database row.
     * @param PermissionGuard|null   $guard      Optional permission guard for `canField(..., 'read')` masking.
     * @param PermissionContext|null $context    Optional security context.
     * @param string                 $moduleName Target module name for field-level permission checks.
     * @param string|null            $timezone   Optional IANA timezone for DST-safe ISO 8601 offset formatting.
     * @return array<string, mixed>
     */
    public function formatCalendarEvent(
        array $rec,
        ?PermissionGuard $guard = null,
        ?PermissionContext $context = null,
        string $moduleName = 'calendar',
        ?string $timezone = null,
    ): array {
        $canRead = static fn(string $field): bool => $guard === null
            || $context === null
            || $guard->canField($context, $moduleName, $field, 'read');

        $color = $canRead('color') ? (string) ($rec['color'] ?? 'primary') : 'primary';
        $bg = $this->resolveEventColorHex($color);
        $subjectRaw = $rec['subject'] ?? $rec['title'] ?? $rec['name'] ?? '';
        $rawSubject = trim((string) $subjectRaw) !== '' ? (string) $subjectRaw : 'Event';
        $subjectField = 'name';
        if (isset($rec['subject'])) {
            $subjectField = 'subject';
        } elseif (isset($rec['title'])) {
            $subjectField = 'title';
        }
        $allDay = (int) ($rec['is_all_day'] ?? $rec['allday'] ?? 0) === 1;
        $tz = $this->resolveValidTimezone($timezone);
        $rawStart = $this->resolveCompositeDateTime(
            (string) ($rec['start_date'] ?? $rec['date_start'] ?? ''),
            (string) ($rec['time_start'] ?? '')
        );
        $rawEnd = $this->resolveCompositeDateTime(
            (string) ($rec['end_date'] ?? $rec['due_date'] ?? $rec['date_start'] ?? ''),
            (string) ($rec['time_end'] ?? '')
        );

        return [
            'id'              => (string) ($rec['id'] ?? ''),
            'title'           => $canRead($subjectField) ? $rawSubject : ('#' . (int) ($rec['id'] ?? 0)),
            'start'           => $this->formatEventDateTime($rawStart, $allDay, $tz),
            'end'             => $this->formatEventDateTime($rawEnd, $allDay, $tz),
            'allDay'          => $allDay,
            'backgroundColor' => $bg,
            'borderColor'     => $bg,
            'extendedProps'   => $this->buildExtendedProps($rec, $canRead),
        ];
    }

    private function resolveCompositeDateTime(string $dateVal, string $timeVal): string
    {
        $date = trim($dateVal);
        $time = trim($timeVal);
        if ($date === '' || $time === '' || str_contains($date, ' ') || str_contains($date, 'T')) {
            return $date;
        }

        return $date . ' ' . $time;
    }

    private function resolveValidTimezone(?string $timezone): ?DateTimeZone
    {
        $trimmed = trim((string) $timezone);
        if ($trimmed === '' || !in_array($trimmed, DateTimeZone::listIdentifiers(), true)) {
            return null;
        }

        return new DateTimeZone($trimmed);
    }

    private function formatEventDateTime(string $raw, bool $allDay, ?DateTimeZone $tz): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }
        $isoCandidate = str_replace(' ', 'T', $trimmed);
        $hasExplicitOffset = preg_match('/(?:Z|[+-]\d{2}:\d{2})$/', $isoCandidate) === 1;
        if ($allDay || $tz === null || $hasExplicitOffset) {
            return $isoCandidate;
        }
        $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $trimmed, $tz)
            ?: DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s', $isoCandidate, $tz);

        return $parsed instanceof DateTimeImmutable ? $parsed->format(DateTimeInterface::ATOM) : $isoCandidate;
    }

    private function resolveEventColorHex(string $color): string
    {
        return match ($color) {
            'success', 'green'  => '#2fb344',
            'warning', 'yellow' => '#f59f00',
            'danger', 'red'     => '#d63939',
            'info', 'azure'     => '#4299e1',
            'purple'            => '#ae3ec9',
            'secondary'         => '#6c757d',
            default             => '#206bc4',
        };
    }

    /**
     * @param array<string, mixed>      $rec
     * @param \Closure(string): bool    $canRead
     * @return array<string, mixed>
     */
    private function buildExtendedProps(array $rec, \Closure $canRead): array
    {
        return [
            'recordId'    => (int) ($rec['id'] ?? 0),
            'eventType'   => $canRead('event_type') ? (string) ($rec['event_type'] ?? 'meeting') : '',
            'status'      => $canRead('status') ? (string) ($rec['status'] ?? 'confirmed') : '',
            'priority'    => $canRead('priority') ? (string) ($rec['priority'] ?? 'normal') : '',
            'location'    => $canRead('location') ? (string) ($rec['location'] ?? '') : '',
            'meetingUrl'  => $canRead('meeting_url') ? (string) ($rec['meeting_url'] ?? '') : '',
            'companyId'   => ($canRead('company_id') && isset($rec['company_id'])) ? (int) $rec['company_id'] : null,
            'contactId'   => ($canRead('contact_id') && isset($rec['contact_id'])) ? (int) $rec['contact_id'] : null,
            'owner'       => ($canRead('owner') && isset($rec['owner'])) ? (int) $rec['owner'] : null,
            'description' => $canRead('description') ? (string) ($rec['description'] ?? '') : '',
        ];
    }
}
