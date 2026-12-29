<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Calendar\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Desk\Calendar\Domain\Repository\CalendarAttendeeRepositoryInterface;
use App\Modules\Workspace\Desk\Calendar\Infrastructure\Repository\SqlCalendarAttendeeRepository;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailRepositoryInterface;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Manages calendar attendees, organizer resolution, RSVP status updates,
 * and date formatting across tiers (t1_, t2_, t3_).
 *
 * @package App\Modules\Workspace\Desk\Calendar\Application\Service
 */
final readonly class CalendarAttendeeManager
{
    private const string DEFAULT_TIMEZONE = 'UTC';
    private const string LANG_PL = 'pl';
    private const string DATE_FORMAT_YMD_HIS = 'Y-m-d H:i:s';
    private const string DEFAULT_ORGANIZER_NAME = 'Ammonly Calendar';

    private CalendarAttendeeRepositoryInterface $repository;

    public function __construct(
        ?PDO $pdo = null,
        ?string $tablePrefix = null,
        private ?MailRepositoryInterface $mailRepo = null,
        ?CalendarAttendeeRepositoryInterface $repository = null,
    ) {
        if ($repository !== null) {
            $this->repository = $repository;
            return;
        }
        if ($pdo === null) {
            throw new InvalidArgumentException(
                'CalendarAttendeeManager requires either a PDO connection or a CalendarAttendeeRepositoryInterface.'
            );
        }

        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->repository = new SqlCalendarAttendeeRepository($pdo, $resolvedPrefix);
    }

    /** Updates an attendee's RSVP status atomically via the persistence repository. */
    public function updateAttendeeStatus(int $calendarId, string $attendeeEmail, string $newStatus): bool
    {
        return $this->repository->updateAttendeesAtomically(
            $calendarId,
            fn(?string $rawAttendees): array => $this->buildUpdatedAttendeesOutcome(
                $rawAttendees,
                $attendeeEmail,
                $newStatus
            )
        );
    }

    /**
     * Resolves active event record by ID (`special_access = 1`).
     *
     * @return array<string, mixed>|null
     */
    public function findCalendarRecord(int $calendarId): ?array
    {
        return $this->repository->findActiveCalendarRecord($calendarId);
    }

    /**
     * Normalizes attendees data into a clean array.
     *
     * @return list<array{name: string, email: string, status: string}>
     */
    public function extractAttendees(mixed $raw): array
    {
        if (is_string($raw) && trim($raw) !== '') {
            $raw = json_decode($raw, true);
        }

        $candidates = [];
        if (is_array($raw)) {
            $candidates = isset($raw['attendees']) && is_array($raw['attendees']) ? $raw['attendees'] : $raw;
        }

        $list = [];
        foreach ($candidates as $item) {
            if (!is_array($item)) {
                continue;
            }
            $email = trim((string) ($item['email'] ?? ''));
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $name = trim((string) ($item['name'] ?? ''));
            $status = strtolower(trim((string) ($item['status'] ?? 'needs-action')));
            $list[] = [
                'name'   => $name !== '' ? $name : $email,
                'email'  => $email,
                'status' => $status,
            ];
        }

        return $list;
    }

    /**
     * @param array<string, mixed> $record
     * @return array{name: string, email: string}
     */
    public function resolveOrganizer(array $record): array
    {
        $userId = (int) ($record['owner'] ?? ($record['created_by'] ?? 1));
        if ($userId > 0) {
            $user = $this->repository->findUserContactById($userId);
            if ($user !== null && filter_var($user['email'], FILTER_VALIDATE_EMAIL)) {
                return $user;
            }
        }

        if ($this->mailRepo !== null) {
            $defaultSmtp = $this->mailRepo->findDefaultSmtp();
            if ($defaultSmtp !== null && filter_var($defaultSmtp->fromEmail, FILTER_VALIDATE_EMAIL)) {
                return [
                    'name'  => $defaultSmtp->fromName !== '' ? $defaultSmtp->fromName : self::DEFAULT_ORGANIZER_NAME,
                    'email' => $defaultSmtp->fromEmail,
                ];
            }
        }

        return ['name' => self::DEFAULT_ORGANIZER_NAME, 'email' => ''];
    }

    public function resolveAttendeeName(mixed $rawAttendees, string $email): string
    {
        $attendees = $this->extractAttendees($rawAttendees);
        $search = strtolower(trim($email));
        foreach ($attendees as $att) {
            if (strtolower($att['email']) === $search && $att['name'] !== '') {
                return $att['name'];
            }
        }

        return $email;
    }

    public function formatEventDate(
        string $startDate,
        string $endDate,
        bool $isAllDay,
        string $lang = self::LANG_PL
    ): string {
        try {
            $tz = new DateTimeZone(self::DEFAULT_TIMEZONE);
            $start = new DateTimeImmutable($startDate, $tz);
            $end = new DateTimeImmutable($endDate, $tz);

            if ($isAllDay) {
                return $lang === self::LANG_PL
                    ? $start->format('d.m.Y') . ' (All day)'
                    : $start->format('M d, Y') . ' (All day)';
            }

            return $this->formatEventTimeRange($start, $end, $lang);
        } catch (Exception $e) {
            error_log('CalendarAttendeeManager::formatEventDate error: ' . $e->getMessage());

            return "{$startDate} - {$endDate}";
        }
    }

    public function resolveAttendeeLocaleByEmail(string $email): ?string
    {
        return $this->repository->findLocaleByEmail($email);
    }

    public static function queryLocaleByEmail(PDO $pdo, string $email, ?string $tablePrefix = null): ?string
    {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver(pdo: $pdo))->resolvePrefix();

        return (new SqlCalendarAttendeeRepository($pdo, $resolvedPrefix))->findLocaleByEmail($email);
    }

    /**
     * @return array{matched: bool, encoded: ?string}
     */
    private function buildUpdatedAttendeesOutcome(
        ?string $rawAttendees,
        string $attendeeEmail,
        string $newStatus
    ): array {
        [$attendeesList, $permissions] = $this->parseAttendeesPayload($rawAttendees);
        [$updatedList, $matched, $changed] = $this->updateAttendeeInList($attendeesList, $attendeeEmail, $newStatus);
        if (!$matched || !$changed) {
            return ['matched' => $matched, 'encoded' => null];
        }

        $payload = $permissions !== []
            ? ['attendees' => $updatedList, 'permissions' => $permissions]
            : ['attendees' => $updatedList];
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE);

        return ['matched' => true, 'encoded' => is_string($encoded) ? $encoded : null];
    }

    private function formatEventTimeRange(DateTimeImmutable $start, DateTimeImmutable $end, string $lang): string
    {
        if ($start->format('Y-m-d') === $end->format('Y-m-d')) {
            $fmt = $lang === self::LANG_PL ? 'd.m.Y' : 'M d, Y';

            return sprintf(
                '%s, %s – %s (%s)',
                $start->format($fmt),
                $start->format('H:i'),
                $end->format('H:i'),
                $start->format('T')
            );
        }

        return sprintf('%s – %s (%s)', $start->format('d.m.Y H:i'), $end->format('d.m.Y H:i'), $end->format('T'));
    }

    /** @return array{0: list<array<string, mixed>>, 1: array<string, mixed>} */
    private function parseAttendeesPayload(?string $rawAttendees): array
    {
        $decoded = is_string($rawAttendees) && $rawAttendees !== '' ? json_decode($rawAttendees, true) : null;
        if (!is_array($decoded)) {
            return [[], []];
        }

        $attendeesList = isset($decoded['attendees']) && is_array($decoded['attendees'])
            ? $decoded['attendees']
            : $decoded;
        $permissions = isset($decoded['permissions']) && is_array($decoded['permissions'])
            ? $decoded['permissions']
            : [];

        return [$attendeesList, $permissions];
    }

    /**
     * @param list<array<string, mixed>> $attendeesList
     * @return array{0: list<array<string, mixed>>, 1: bool, 2: bool}
     */
    private function updateAttendeeInList(array $attendeesList, string $attendeeEmail, string $newStatus): array
    {
        $matched = false;
        $changed = false;
        $normalizedEmail = strtolower(trim($attendeeEmail));
        $normalizedStatus = strtolower(trim($newStatus));

        foreach ($attendeesList as &$att) {
            if (!is_array($att) || strtolower(trim((string) ($att['email'] ?? ''))) !== $normalizedEmail) {
                continue;
            }
            $matched = true;
            if (strtolower(trim((string) ($att['status'] ?? ''))) !== $normalizedStatus) {
                $att['status'] = $normalizedStatus;
                $att['responded_at'] = date(self::DATE_FORMAT_YMD_HIS);
                $changed = true;
            }
        }
        unset($att);

        return [$attendeesList, $matched, $changed];
    }
}
