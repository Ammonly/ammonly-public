<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Calendar\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Calendar\Domain\Repository\CalendarAttendeeRepositoryInterface;
use App\Modules\Workspace\Desk\Calendar\Infrastructure\Repository\SqlCalendarAttendeeRepository;
use Exception;
use InvalidArgumentException;
use PDO;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Reader;

/**
 * Inbound Email Processor for standard RFC 6047 iTIP METHOD:REPLY calendar responses across tiers (p_, h_, c_, s_).
 *
 * Automatically parses incoming iCalendar replies sent by email servers (Gmail, Outlook, Apple Mail)
 * and updates attendee RSVP status in the CRM calendar database.
 *
 * @package App\Modules\Workspace\Desk\Calendar\Application\Service
 */
final readonly class InboundCalendarReplyProcessor
{
    private const string PARTSTAT_ACCEPTED = 'accepted';
    private const string PARTSTAT_DECLINED = 'declined';
    private const string PARTSTAT_TENTATIVE = 'tentative';

    private CalendarAttendeeRepositoryInterface $repository;
    private ?PDO $pdo;
    private string $resolvedPrefix;

    public function __construct(
        private CalendarInvitationServiceInterface $invitationService,
        ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?CalendarAttendeeRepositoryInterface $repository = null
    ) {
        $this->pdo = $pdo;
        $this->resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if ($repository !== null) {
            $this->repository = $repository;
            return;
        }
        if ($pdo === null) {
            throw new InvalidArgumentException(
                'InboundCalendarReplyProcessor requires either a PDO connection'
                . ' or a CalendarAttendeeRepositoryInterface.'
            );
        }

        $this->repository = new SqlCalendarAttendeeRepository($pdo, $this->resolvedPrefix);
    }

    /**
     * Inspects and processes incoming email raw payload or attachments for iTIP replies.
     *
     * @param string       $fromEmail   Responding sender email.
     * @param string       $subject     Email subject.
     * @param list<string> $icsContents List of raw iCalendar strings found in email parts or attachments.
     * @return array{handled: bool, calendar_id?: int, status?: string, uid?: string}
     */
    public function processInboundReply(
        string $fromEmail,
        string $subject,
        array $icsContents,
        string $spfStatus = 'none',
        string $dkimStatus = 'none',
        string $dmarcStatus = 'none',
    ): array {
        $senderEmail = strtolower(trim($fromEmail));
        $policy = strtolower(trim(RuntimeSettingResolver::getString(
            'mail.inbound_calendar_rsvp_policy',
            $this->pdo,
            $this->resolvedPrefix,
            'ics_verified_sender'
        )));
        if (
            $senderEmail === ''
            || !filter_var($senderEmail, FILTER_VALIDATE_EMAIL)
            || !$this->isSenderAuthenticatedForRsvp($policy, $spfStatus, $dkimStatus, $dmarcStatus)
        ) {
            return ['handled' => false];
        }

        foreach ($icsContents as $ics) {
            $parsed = $this->parseIcsReply($ics, $senderEmail);
            if ($parsed !== null) {
                $updated = $this->applyReplyUpdate($parsed['uid'], $parsed['email'], $parsed['status']);
                if ($updated['success']) {
                    return [
                        'handled'     => true,
                        'calendar_id' => $updated['calendar_id'],
                        'status'      => $parsed['status'],
                        'uid'         => $parsed['uid'],
                    ];
                }
            }
        }
        $allowSubjectFallback = $policy === 'ics_or_subject_verified_sender';

        return ($allowSubjectFallback ? $this->tryProcessSubjectFallback($subject, $senderEmail) : null)
            ?? ['handled' => false];
    }

    private function isSenderAuthenticatedForRsvp(
        string $policy,
        string $spfStatus,
        string $dkimStatus,
        string $dmarcStatus,
    ): bool {
        if (in_array($policy, ['disabled', 'off'], true)) {
            return false;
        }
        $spf = strtolower(trim($spfStatus));
        $dkim = strtolower(trim($dkimStatus));
        $dmarc = strtolower(trim($dmarcStatus));
        $hasFailure = in_array($spf, ['fail', 'softfail'], true) || $dkim === 'fail' || $dmarc === 'fail';

        return !$hasFailure && ($spf === 'pass' || $dkim === 'pass' || $dmarc === 'pass');
    }

    /**
     * Parses raw iCalendar payload via Sabre VObject and verifies root METHOD:REPLY and sender-attendee alignment.
     *
     * @return array{uid: string, email: string, status: string}|null
     */
    public function parseIcsReply(string $icsContent, string $fallbackEmail): ?array
    {
        $senderEmail = strtolower(trim($fallbackEmail));
        if (
            $senderEmail === ''
            || !filter_var($senderEmail, FILTER_VALIDATE_EMAIL)
            || trim($icsContent) === ''
        ) {
            return null;
        }

        try {
            $vcal = Reader::read($icsContent);

            return $vcal instanceof VCalendar ? $this->extractReplyFromVCalendar($vcal, $senderEmail) : null;
        } catch (Exception $e) {
            error_log('InboundCalendarReplyProcessor: Failed to parse ICS reply: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * @return array{handled: true, calendar_id: int, status: string, uid: string}|null
     */
    private function tryProcessSubjectFallback(string $subject, string $senderEmail): ?array
    {
        $subjectParsed = $this->parseSubjectReply($subject);
        if ($subjectParsed === null) {
            return null;
        }

        $matchedEvent = $this->repository->findActiveEventBySubjectAndAttendee($subjectParsed['subject'], $senderEmail);
        if (
            $matchedEvent === null
            || !$this->invitationService->updateAttendeeStatus(
                (int) $matchedEvent['id'],
                $senderEmail,
                $subjectParsed['status']
            )
        ) {
            return null;
        }

        return [
            'handled'     => true,
            'calendar_id' => (int) $matchedEvent['id'],
            'status'      => $subjectParsed['status'],
            'uid'         => (string) ($matchedEvent['c_uid'] ?? ''),
        ];
    }

    /**
     * @return array{uid: string, email: string, status: string}|null
     */
    private function extractReplyFromVCalendar(VCalendar $vcal, string $senderEmail): ?array
    {
        $isReply = strtoupper(trim((string) ($vcal->METHOD ?? ''))) === 'REPLY';
        /** @var VEvent|null $event */
        $event = $vcal->VEVENT ?? null;
        $uid = $event instanceof VEvent ? trim((string) ($event->UID ?? '')) : '';
        if (!$isReply || !($event instanceof VEvent) || $uid === '') {
            return null;
        }

        $matchedPartStat = $this->resolveSenderPartStat($event, $senderEmail);
        if ($matchedPartStat === null) {
            return null;
        }

        $status = match ($matchedPartStat) {
            'DECLINED'  => self::PARTSTAT_DECLINED,
            'TENTATIVE' => self::PARTSTAT_TENTATIVE,
            default     => self::PARTSTAT_ACCEPTED,
        };

        return [
            'uid'    => $uid,
            'email'  => $senderEmail,
            'status' => $status,
        ];
    }

    private function resolveSenderPartStat(VEvent $event, string $senderEmail): ?string
    {
        foreach ($event->select('ATTENDEE') as $att) {
            $attEmail = strtolower(trim(str_ireplace('mailto:', '', (string) $att)));
            if ($attEmail === $senderEmail && filter_var($attEmail, FILTER_VALIDATE_EMAIL) !== false) {
                return isset($att['PARTSTAT'])
                    ? strtoupper(trim((string) $att['PARTSTAT']))
                    : 'ACCEPTED';
            }
        }

        return null;
    }

    /**
     * Applies parsed iTIP reply status to the corresponding active calendar record.
     *
     * @return array{success: bool, calendar_id?: int}
     */
    private function applyReplyUpdate(string $uid, string $attendeeEmail, string $status): array
    {
        $calendarId = $this->repository->findActiveEventIdByUid($uid);
        if ($calendarId === null) {
            return ['success' => false];
        }

        $ok = $this->invitationService->updateAttendeeStatus($calendarId, $attendeeEmail, $status);

        return ['success' => $ok, 'calendar_id' => $calendarId];
    }

    /**
     * Parses standard subject line prefixes (Accepted / Declined / Tentative).
     *
     * @return array{status: string, subject: string}|null
     */
    private function parseSubjectReply(string $subject): ?array
    {
        $clean = trim($subject);
        $patterns = [
            '/^(?:accepted|zaakceptowano|przyj\x{0119}to):\s*(.+)$/iu' => self::PARTSTAT_ACCEPTED,
            '/^(?:declined|odrzucono|odrzucone):\s*(.+)$/i'           => self::PARTSTAT_DECLINED,
            '/^(?:tentative|niepewne|by\x{0107} mo\x{017c}e):\s*(.+)$/iu' => self::PARTSTAT_TENTATIVE,
        ];

        foreach ($patterns as $pattern => $status) {
            if (preg_match($pattern, $clean, $matches)) {
                return [
                    'status'  => $status,
                    'subject' => trim($matches[1]),
                ];
            }
        }

        return null;
    }
}
