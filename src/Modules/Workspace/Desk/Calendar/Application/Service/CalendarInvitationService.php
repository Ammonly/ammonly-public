<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Calendar\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailRepositoryInterface;
use PDO;
use Twig\Environment as TwigEnvironment;

/**
 * Orchestrates event invitation lifecycle, email dispatching, iTIP generation, and RSVP updates.
 *
 * Coordinates bilingual email templates, RFC 5545/6047 .ics attachments, secure HMAC tokens,
 * and automatic iTIP METHOD:REPLY notifications to organizers.
 *
 * @package App\Modules\Workspace\Desk\Calendar\Application\Service
 */
final readonly class CalendarInvitationService implements CalendarInvitationServiceInterface
{
    private CalendarAttendeeManager $attendeeManager;
    private CalendarInvitationMailer $mailer;
    private string $baseUrl;
    private string $tablePrefix;

    /**
     * CalendarInvitationService constructor.
     *
     * @param CalendarIcsGenerator          $icsGenerator    iTIP RFC 5545 generator.
     * @param CalendarRsvpTokenService      $tokenService    Cryptographic HMAC token service.
     * @param TwigEnvironment               $twig            Twig template engine.
     * @param MailRepositoryInterface       $mailRepo        Mail queue repository.
     * @param PDO                           $pdo             Database handle.
     * @param string|null                   $tablePrefix     Database table prefix (resolves dynamically if null).
     * @param string|null                   $baseUrl         Base application URL for RSVP links.
     * @param CalendarAttendeeManager|null  $attendeeManager Optional attendee manager instance.
     * @param CalendarInvitationMailer|null $mailer          Optional mailer instance.
     */
    public function __construct(
        private CalendarIcsGenerator $icsGenerator,
        private CalendarRsvpTokenService $tokenService,
        private TwigEnvironment $twig,
        private MailRepositoryInterface $mailRepo,
        private PDO $pdo,
        ?string $tablePrefix = null,
        ?string $baseUrl = null,
        ?CalendarAttendeeManager $attendeeManager = null,
        ?CalendarInvitationMailer $mailer = null,
    ) {
        $this->baseUrl = $baseUrl ?? (string) ($_ENV['APP_BASE_URL'] ?? getenv('APP_BASE_URL') ?: '');
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->attendeeManager = $attendeeManager ?? new CalendarAttendeeManager(
            $this->pdo,
            $this->tablePrefix,
            $this->mailRepo
        );
        $this->mailer = $mailer ?? new CalendarInvitationMailer(
            $this->icsGenerator,
            $this->tokenService,
            $this->twig,
            $this->mailRepo,
            $this->attendeeManager,
            $this->baseUrl,
            $this->pdo,
            null,
            null,
            null,
            $this->tablePrefix
        );
    }

    /**
     * Sends or queues invitation emails for all attendees of an event.
     */
    public function sendEventInvitations(array $record, string $action = 'create'): int
    {
        return $this->mailer->sendEventInvitations($record, $action);
    }

    /**
     * Sends an iTIP METHOD:REPLY notification email to the organizer when an attendee RSVPs.
     */
    public function sendOrganizerRsvpNotification(array $record, string $attendeeEmail, string $response): bool
    {
        return $this->mailer->sendOrganizerRsvpNotification($record, $attendeeEmail, $response);
    }

    /**
     * Updates an attendee's RSVP status in the database JSON column.
     */
    public function updateAttendeeStatus(int $calendarId, string $attendeeEmail, string $newStatus): bool
    {
        return $this->attendeeManager->updateAttendeeStatus($calendarId, $attendeeEmail, $newStatus);
    }

    /**
     * Resolves organizer details from event record owner or fallback.
     */
    public function resolveOrganizer(array $record): array
    {
        return $this->attendeeManager->resolveOrganizer($record);
    }

    /**
     * Resolves event record by ID.
     */
    public function findCalendarRecord(int $calendarId): ?array
    {
        return $this->attendeeManager->findCalendarRecord($calendarId);
    }

    /**
     * Normalizes attendees data into a clean array.
     */
    public function extractAttendees(mixed $raw): array
    {
        return $this->attendeeManager->extractAttendees($raw);
    }

    /**
     * Formats start and end dates into localized human-readable string.
     */
    public function formatEventDate(
        string $startDate,
        string $endDate,
        bool $isAllDay,
        string $lang = 'pl'
    ): string {
        return $this->attendeeManager->formatEventDate($startDate, $endDate, $isAllDay, $lang);
    }
}
