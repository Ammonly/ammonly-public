<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Calendar\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Mail\Infrastructure\Repository\SqlSystemMailTemplateRepository;
use App\Core\Template\Application\Service\TemplateCompilerService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Calendar\Infrastructure\Storage\CalendarIcsTempStorage;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailQueueItem;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailRepositoryInterface;
use DateTimeImmutable;
use Exception;
use PDO;
use Twig\Environment as TwigEnvironment;

/**
 * Generates iTIP ICS attachments, renders `#22 mail_templates` (`CALENDAR_INVITE`, `CALENDAR_UPDATE`,
 * `CALENDAR_CANCEL`, `CALENDAR_RSVP_NOTICE`) via `TemplateCompilerService`, and enqueues invitations.
 *
 * @package App\Modules\Workspace\Desk\Calendar\Application\Service
 */
final readonly class CalendarInvitationMailer
{
    private const string DEFAULT_LOCALE = 'en';
    private const string DEFAULT_EVENT_SUBJECT = 'Calendar Event';

    private string $baseUrl;
    private string $defaultLocale;
    private string $tablePrefix;
    private CalendarIcsTempStorage $icsStorage;
    private SqlSystemMailTemplateRepository $mailTemplateRepo;
    private TemplateCompilerService $compiler;

    public function __construct(
        private CalendarIcsGenerator $icsGenerator,
        private CalendarRsvpTokenService $tokenService,
        TwigEnvironment $twig,
        private MailRepositoryInterface $mailRepo,
        private CalendarAttendeeManager $attendeeManager,
        ?string $baseUrl = null,
        private ?PDO $pdo = null,
        ?string $defaultLocale = null,
        ?SqlSystemMailTemplateRepository $mailTemplateRepo = null,
        ?TemplateCompilerService $compiler = null,
        ?string $tablePrefix = null,
        ?string $icsStorageDir = null,
    ) {
        unset($twig);
        $this->baseUrl = $baseUrl ?? (string) ($_ENV['APP_BASE_URL'] ?? getenv('APP_BASE_URL') ?: '');
        $rawDefault = strtolower(trim($defaultLocale ?? (string) ($_ENV['APP_LOCALE'] ?? getenv('APP_LOCALE') ?: '')));
        $code = substr($rawDefault, 0, 2);
        $this->defaultLocale = ($code !== '' && ctype_alpha($code)) ? $code : self::DEFAULT_LOCALE;
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->mailTemplateRepo = $mailTemplateRepo
            ?? new SqlSystemMailTemplateRepository($this->pdo, $this->tablePrefix);
        $this->compiler = $compiler ?? new TemplateCompilerService();
        $this->icsStorage = new CalendarIcsTempStorage($icsStorageDir, $this->tablePrefix);
    }

    /**
     * Sends or queues invitation emails for all attendees of an event.
     *
     * @param array<string, mixed> $record Calendar record data.
     * @param string               $action Action type: 'create', 'update', or 'cancel'.
     */
    public function sendEventInvitations(array $record, string $action = 'create'): int
    {
        $calendarId = (int) ($record['id'] ?? 0);
        $attendees = $calendarId > 0
            ? $this->attendeeManager->extractAttendees($record['attendees'] ?? null)
            : [];
        $defaultSmtp = $attendees !== [] ? $this->mailRepo->findDefaultSmtp() : null;
        if ($attendees === [] || $defaultSmtp === null) {
            return 0;
        }

        $organizer = $this->attendeeManager->resolveOrganizer($record);
        $count = 0;
        foreach ($attendees as $att) {
            if ($this->enqueueAttendeeInvitation($record, $attendees, $organizer, $att, $action, $defaultSmtp->id)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Sends an iTIP METHOD:REPLY notification email to the organizer when an attendee RSVPs.
     *
     * @param array<string, mixed> $record
     */
    public function sendOrganizerRsvpNotification(
        array $record,
        string $attendeeEmail,
        string $response
    ): bool {
        $organizer = $this->attendeeManager->resolveOrganizer($record);
        $defaultSmtp = ($organizer['email'] !== '' && filter_var($organizer['email'], FILTER_VALIDATE_EMAIL))
            ? $this->mailRepo->findDefaultSmtp()
            : null;
        if ($defaultSmtp === null) {
            return false;
        }

        $attendeeName = $this->attendeeManager->resolveAttendeeName($record['attendees'] ?? null, $attendeeEmail);
        $icsReply = $this->icsGenerator->generateReply(
            $record,
            $organizer,
            $attendeeEmail,
            $attendeeName,
            $response
        );

        $calendarId = (int) ($record['id'] ?? 0);
        $icsFilePath = $this->icsStorage->write($calendarId, 'reply_' . $attendeeEmail, $icsReply);
        $enqueued = false;

        try {
            $orgLang = $this->resolveAttendeeLanguage(['email' => $organizer['email']]);
            $tpl = $this->mailTemplateRepo->resolveTemplateWithDefaults('CALENDAR_RSVP_NOTICE', $orgLang);
            if ($tpl === null) {
                error_log('[CalendarInvitationMailer] Missing CALENDAR_RSVP_NOTICE mail template.');

                return false;
            }
            $statusText = match ($response) {
                'accepted' => 'Accepted',
                'declined' => 'Declined',
                default    => 'Tentative',
            };
            $vars = [
                'subject'        => (string) ($record['subject'] ?? self::DEFAULT_EVENT_SUBJECT),
                'attendee_name'  => $attendeeName,
                'attendee_email' => $attendeeEmail,
                'status_text'    => $statusText,
                'response'       => $response,
                'organizer'      => $organizer,
            ];

            $subject = $this->renderPlainText($tpl['subject'], $vars);
            $bodyHtml = $this->compiler->render($tpl['body_html'], $vars);
            $bodyText = $tpl['body_text'] !== null && $tpl['body_text'] !== ''
                ? $this->renderPlainText($tpl['body_text'], $vars)
                : strip_tags($bodyHtml);

            $this->mailRepo->enqueue(new MailQueueItem(
                id: 0,
                templateId: $tpl['id'] > 0 ? $tpl['id'] : null,
                smtpId: $tpl['smtp_id'] ?? $defaultSmtp->id,
                recipientEmail: $organizer['email'],
                recipientName: $organizer['name'],
                subject: $subject,
                bodyHtml: $bodyHtml,
                bodyText: $bodyText,
                attachments: [$icsFilePath],
                priority: 'high',
                dispatchMode: 'automatic'
            ));
            $enqueued = true;

            return true;
        } finally {
            if (!$enqueued) {
                $this->icsStorage->cleanup($icsFilePath);
            }
        }
    }

    /**
     * Removes a batch of temporary `.ics` attachment files inside the sandboxed storage directory.
     *
     * @param list<string> $paths
     */
    public function cleanupTempIcsFiles(array $paths): void
    {
        $this->icsStorage->cleanupMany($paths);
    }

    /**
     * Returns the configured private storage directory for transient `.ics` attachments.
     */
    public function getIcsStorageDir(): string
    {
        return $this->icsStorage->getStorageDir();
    }

    /**
     * @param array<string, mixed>                                     $record
     * @param list<array{name: string, email: string, status: string}> $attendees
     * @param array{name: string, email: string}                       $organizer
     * @param array{name: string, email: string, status: string}       $att
     */
    private function enqueueAttendeeInvitation(
        array $record,
        array $attendees,
        array $organizer,
        array $att,
        string $action,
        int $smtpId
    ): bool {
        $email = trim($att['email'] ?? '');
        if (
            $email === ''
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || strtolower($email) === strtolower($organizer['email'])
        ) {
            return false;
        }

        $calendarId = (int) ($record['id'] ?? 0);
        $lang = $this->resolveAttendeeLanguage($att);
        $token = $this->tokenService->generateToken($calendarId, $email);
        $icsContent = $action === 'cancel'
            ? $this->icsGenerator->generateCancel($record, $attendees, $organizer)
            : $this->icsGenerator->generateRequest($record, $attendees, $organizer, $email);

        $icsFilePath = $this->icsStorage->write($calendarId, $email, $icsContent);
        $enqueued = false;
        try {
            $tplCode = match ($action) {
                'cancel' => 'CALENDAR_CANCEL',
                'update' => 'CALENDAR_UPDATE',
                default  => 'CALENDAR_INVITE',
            };
            $tpl = $this->mailTemplateRepo->resolveTemplateWithDefaults($tplCode, $lang);
            if ($tpl === null) {
                error_log(sprintf('[CalendarInvitationMailer] Missing %s mail template.', $tplCode));

                return false;
            }
            $context = $this->buildTemplateContext($record, $attendees, $organizer, $att, $action, $lang, $token);
            $subject = $this->renderPlainText($tpl['subject'], $context);
            $htmlBody = $this->compiler->render($tpl['body_html'], $context);
            $textBody = $tpl['body_text'] !== null && $tpl['body_text'] !== ''
                ? $this->renderPlainText($tpl['body_text'], $context)
                : strip_tags($htmlBody);

            $this->mailRepo->enqueue(new MailQueueItem(
                id: 0,
                templateId: $tpl['id'] > 0 ? $tpl['id'] : null,
                smtpId: $tpl['smtp_id'] ?? $smtpId,
                recipientEmail: $email,
                recipientName: $att['name'] ?? null,
                subject: $subject,
                bodyHtml: $htmlBody,
                bodyText: $textBody,
                attachments: [$icsFilePath],
                priority: $action === 'cancel' ? 'urgent' : 'high',
                dispatchMode: 'automatic'
            ));
            $enqueued = true;

            return true;
        } finally {
            if (!$enqueued) {
                $this->icsStorage->cleanup($icsFilePath);
            }
        }
    }

    /**
     * @param array<string, mixed>                                     $record
     * @param list<array{name: string, email: string, status: string}> $attendees
     * @param array{name: string, email: string}                       $organizer
     * @param array{name: string, email: string, status: string}       $currentAttendee
     * @return array<string, mixed>
     */
    private function buildTemplateContext(
        array $record,
        array $attendees,
        array $organizer,
        array $currentAttendee,
        string $action,
        string $lang,
        string $token
    ): array {
        $startRaw = (string) ($record['start_date'] ?? '');
        $endRaw = (string) ($record['end_date'] ?? '');
        $startForDisplay = trim($startRaw) !== '' ? $startRaw : 'now';
        $endForDisplay = trim($endRaw) !== '' ? $endRaw : '+1 hour';
        $isAllDay = ((int) ($record['is_all_day'] ?? 0)) === 1;
        $baseUrl = rtrim($this->baseUrl, '/');
        $rsvpBase = "{$baseUrl}/calendar/rsvp?token={$token}&lang={$lang}";

        return [
            'event_id'           => (int) ($record['id'] ?? 0),
            'record'             => $record,
            'current_attendee'   => $currentAttendee,
            'subject'            => (string) ($record['subject'] ?? self::DEFAULT_EVENT_SUBJECT),
            'location'           => (string) ($record['location'] ?? ''),
            'meeting_url'        => (string) ($record['meeting_url'] ?? ''),
            'description'        => (string) ($record['description'] ?? ''),
            'organizer'          => $organizer,
            'attendees'          => $attendees,
            'lang'               => $lang,
            'is_cancelled'       => $action === 'cancel',
            'is_updated'         => $action === 'update',
            'update_notice'      => $action === 'update' ? 'Schedule or details updated' : null,
            'start_iso'          => $this->formatIsoTimestamp($startRaw, 'now'),
            'end_iso'            => $this->formatIsoTimestamp($endRaw, '+1 hour'),
            'formatted_date'     => $this->attendeeManager->formatEventDate(
                $startForDisplay,
                $endForDisplay,
                $isAllDay,
                $lang
            ),
            'old_formatted_date' => null,
            'rsvp_yes_url'       => "{$rsvpBase}&response=accepted",
            'rsvp_maybe_url'     => "{$rsvpBase}&response=tentative",
            'rsvp_no_url'        => "{$rsvpBase}&response=declined",
        ];
    }

    private function formatIsoTimestamp(string $rawDate, string $fallbackRelative): string
    {
        $trimmed = trim($rawDate);
        if ($trimmed === '') {
            return (new DateTimeImmutable($fallbackRelative))->format(DateTimeImmutable::ATOM);
        }

        try {
            return (new DateTimeImmutable($trimmed))->format(DateTimeImmutable::ATOM);
        } catch (Exception $e) {
            error_log('CalendarInvitationMailer: Invalid event timestamp "' . $trimmed . '": ' . $e->getMessage());

            return '';
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function renderPlainText(string $templateSource, array $context): string
    {
        $rendered = $this->compiler->render($templateSource, $context);

        return trim(html_entity_decode($rendered, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * @param array{name?: string, email: string, status?: string, locale?: string, language_code?: string} $attendee
     */
    private function resolveAttendeeLanguage(array $attendee): string
    {
        $explicit = strtolower(trim((string) ($attendee['locale'] ?? ($attendee['language_code'] ?? ''))));
        if ($explicit !== '' && ctype_alpha(substr($explicit, 0, 2))) {
            return substr($explicit, 0, 2);
        }

        $email = strtolower(trim($attendee['email']));
        $dbLocale = $this->pdo !== null
            ? CalendarAttendeeManager::queryLocaleByEmail($this->pdo, $email, $this->tablePrefix)
            : $this->attendeeManager->resolveAttendeeLocaleByEmail($email);

        return $dbLocale ?? $this->defaultLocale;
    }
}
