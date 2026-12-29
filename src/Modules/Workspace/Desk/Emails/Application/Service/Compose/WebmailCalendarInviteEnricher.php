<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Compose;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Modules\Workspace\Desk\Calendar\Application\Service\CalendarIcsGenerator;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\WebmailCalendarInviteRepositoryInterface;
use App\Shared\Utils\JsonArrayHelper;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;

/**
 * Enriches webmail compose drawer with Google Calendar style invitation and preloads invite.ics.
 *
 * @package App\Modules\Workspace\Desk\Emails\Presentation\Htmx
 */
final readonly class WebmailCalendarInviteEnricher
{
    public function __construct(
        private TwigEnvironment $twig,
        private CurrentUser $currentUser,
        private WebmailAttachmentStagingService $stagingService,
        private ?WebmailCalendarInviteRepositoryInterface $inviteRepo = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    /**
     * @param array<string, mixed> $params
     * @return array{0: string, 1: string, 2: string, 3: array<int, array<string, string>>, 4: string}
     */
    public function enrichWithCalendarInvite(
        int $recordId,
        array $params,
        string $to,
        string $subject,
        string $replyBody,
        string $bcc,
        ?PermissionContext $permContext = null
    ): array {
        $record = $this->resolveReadableCalendarEvent($recordId, $permContext);
        if ($record === null) {
            return [$to, $subject, $replyBody, [], $bcc];
        }

        $attendees = $this->extractEventAttendees($record['attendees'] ?? null);
        $organizer = $this->resolveEventOrganizer($record);

        $uniqueBcc = $this->collectAttendeeEmails($attendees);
        if ($uniqueBcc !== []) {
            $bcc = implode(', ', $uniqueBcc);
        }

        if ($to === '' && $organizer['email'] !== '') {
            $to = $organizer['email'];
        }

        $startDate = (string) ($record['start_date'] ?? 'now');
        $endDate = (string) ($record['end_date'] ?? '+1 hour');
        $isAllDay = ((int) ($record['is_all_day'] ?? 0)) === 1;
        $lang = strtolower((string) ($params['lang'] ?? 'pl'));
        if (!in_array($lang, ['pl', 'en'], true)) {
            $lang = 'pl';
        }

        $formattedDate = $this->formatCalendarDate($startDate, $endDate, $isAllDay, $lang);
        $eventTitle = trim((string) ($record['subject'] ?? 'Meeting'));

        if ($subject === '') {
            $subject = sprintf('Invitation: %s – %s', $eventTitle, $formattedDate);
        }

        $renderedBody = $this->renderCalendarInvitationBody(
            $record,
            $formattedDate,
            $organizer,
            $attendees,
            $lang
        );
        $replyBody = $renderedBody !== '' ? HtmlSanitizerService::sanitizeRichText($renderedBody) : '';

        $preloadedAttachments = $this->generatePreloadedIcsAttachment($record, $attendees, $organizer);

        return [$to, $subject, $replyBody, $preloadedAttachments, $bcc];
    }

    /**
     * @param list<array{name: string, email: string, status: string}> $attendees
     * @return list<string>
     */
    private function collectAttendeeEmails(array $attendees): array
    {
        $emails = [];
        foreach ($attendees as $att) {
            $email = trim((string) ($att['email'] ?? ''));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $emails[] = $email;
            }
        }

        return array_values(array_unique($emails));
    }

    /**
     * @param array<string, mixed>                                     $record
     * @param list<array{name: string, email: string, status: string}> $attendees
     * @param array{name: string, email: string}                       $organizer
     */
    private function renderCalendarInvitationBody(
        array $record,
        string $formattedDate,
        array $organizer,
        array $attendees,
        string $lang
    ): string {
        $eventTitle = trim((string) ($record['subject'] ?? 'Meeting'));
        $startDate = (string) ($record['start_date'] ?? 'now');
        $endDate = (string) ($record['end_date'] ?? '+1 hour');

        $context = [
            'subject'            => $eventTitle,
            'location'           => (string) ($record['location'] ?? ''),
            'meeting_url'        => (string) ($record['meeting_url'] ?? ''),
            'description'        => (string) ($record['description'] ?? ''),
            'organizer'          => $organizer,
            'attendees'          => $attendees,
            'lang'               => $lang,
            'is_cancelled'       => false,
            'is_updated'         => false,
            'update_notice'      => null,
            'start_iso'          => date('c', strtotime($startDate)),
            'end_iso'            => date('c', strtotime($endDate)),
            'formatted_date'     => $formattedDate,
            'old_formatted_date' => null,
            'target_email'       => '',
            'rsvp_yes_url'       => '',
            'rsvp_no_url'        => '',
            'rsvp_maybe_url'     => '',
            'rsvp_more_url'      => '',
        ];

        $tpl = $lang === 'pl'
            ? 'mail/calendar/invitation_google_style_pl.twig'
            : 'mail/calendar/invitation_google_style_en.twig';

        try {
            return $this->twig->render($tpl, $context);
        } catch (Exception) {
            return sprintf(
                '<p>Meeting invitation: <strong>%s</strong> (%s)</p>',
                htmlspecialchars($eventTitle, ENT_QUOTES, 'UTF-8'),
                htmlspecialchars($formattedDate, ENT_QUOTES, 'UTF-8')
            );
        }
    }

    /**
     * @param array<string, mixed>                                     $record
     * @param list<array{name: string, email: string, status: string}> $attendees
     * @param array{name: string, email: string}                       $organizer
     * @return array<int, array<string, string>>
     */
    private function generatePreloadedIcsAttachment(array $record, array $attendees, array $organizer): array
    {
        try {
            $icsGenerator = new CalendarIcsGenerator();
            $icsContent = $icsGenerator->generateRequest($record, $attendees, $organizer);
            $token = bin2hex(random_bytes(16));

            $staged = $this->stagingService->stageFile(
                $token,
                'invite.ics',
                'text/calendar; charset=UTF-8; method=REQUEST',
                $icsContent,
                (int) $this->currentUser->getId()
            );

            return [$staged];
        } catch (Exception $e) {
            error_log('[WebmailCalendarInviteEnricher] Failed to build ics invite: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveReadableCalendarEvent(int $recordId, ?PermissionContext $permContext): ?array
    {
        if (
            $this->permissionGuard === null
            || $permContext === null
            || !$permContext->isAuthenticated()
            || !$this->permissionGuard->canView($permContext, 'calendar', 'calendar')
        ) {
            return null;
        }

        $record = $this->lookupCalendarEvent($recordId, $permContext);
        if ($record === null || (isset($record['special_access']) && (int) $record['special_access'] !== 1)) {
            return null;
        }

        $canRead = $this->permissionGuard->canRecord($permContext, $record + ['module_name' => 'calendar'], 'read');

        return $canRead ? $record : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lookupCalendarEvent(int $recordId, ?PermissionContext $permContext = null): ?array
    {
        return $this->inviteRepo?->lookupCalendarEvent($recordId, $permContext);
    }

    /**
     * @return list<array{name: string, email: string, status: string}>
     */
    private function extractEventAttendees(mixed $raw): array
    {
        $decoded = JsonArrayHelper::decode($raw);
        $candidates = isset($decoded['attendees']) && is_array($decoded['attendees'])
            ? $decoded['attendees']
            : array_values($decoded);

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
    private function resolveEventOrganizer(array $record): array
    {
        $userId = (int) ($record['owner'] ?? ($record['created_by'] ?? $this->currentUser->getId()));
        $organizer = $this->inviteRepo?->resolveEventOrganizer($userId);
        if ($organizer !== null) {
            return $organizer;
        }

        return [
            'name'  => 'Calendar',
            'email' => '',
        ];
    }

    private function formatCalendarDate(string $startDate, string $endDate, bool $isAllDay, string $lang): string
    {
        try {
            $tz = new DateTimeZone('UTC');
            $start = new DateTimeImmutable($startDate, $tz);
            $end = new DateTimeImmutable($endDate, $tz);

            return $this->buildCalendarDateTimeString($start, $end, $isAllDay, $lang);
        } catch (Exception $e) {
            error_log('Calendar date formatting failed: ' . $e->getMessage());
            return "{$startDate} - {$endDate}";
        }
    }

    private function buildCalendarDateTimeString(
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        bool $isAllDay,
        string $lang
    ): string {
        if ($isAllDay) {
            return $lang === 'pl'
                ? $start->format('d.m.Y') . ' (All day)'
                : $start->format('M d, Y') . ' (All day)';
        }

        $dateFormat = $lang === 'pl' ? 'd.m.Y' : 'M d, Y';
        if ($start->format('Y-m-d') === $end->format('Y-m-d')) {
            return sprintf(
                '%s, %s – %s (UTC)',
                $start->format($dateFormat),
                $start->format('H:i'),
                $end->format('H:i')
            );
        }

        return sprintf('%s – %s (UTC)', $start->format('d.m.Y H:i'), $end->format('d.m.Y H:i'));
    }
}
