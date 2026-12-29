<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Calendar\Application\Listener;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Event\RecordCreatedEvent;
use App\Core\Engine\Domain\Event\RecordDeletedEvent;
use App\Core\Engine\Domain\Event\RecordUpdatedEvent;
use App\Modules\Workspace\Desk\Calendar\Application\Service\CalendarInvitationServiceInterface;
use Exception;

/**
 * PSR-14 Record Event Listener for Automatic Calendar Invitations and Status Notifications.
 *
 * Automatically dispatches RFC 5545/6047 invitation emails with .ics attachments and RSVP buttons
 * whenever calendar events with attendees are created, updated, or deleted.
 *
 * @package App\Modules\Workspace\Desk\Calendar\Application\Listener
 */
final readonly class CalendarInvitationRecordListener
{
    private const string MODULE_CALENDAR = 'calendar';
    private const string STATUS_CANCELLED = 'cancelled';

    public function __construct(
        private CalendarInvitationServiceInterface $invitationService
    ) {
    }

    /**
     * Handles newly created calendar records.
     */
    public function onRecordCreated(RecordCreatedEvent $event): void
    {
        if ($event->moduleName !== self::MODULE_CALENDAR) {
            return;
        }

        try {
            $record = $this->invitationService->findCalendarRecord($event->recordId);
            if ($record === null) {
                $record = array_merge($event->payload, ['id' => $event->recordId]);
            }

            $attendees = $this->invitationService->extractAttendees($record['attendees'] ?? null);
            if (!empty($attendees)) {
                $this->invitationService->sendEventInvitations($record, 'create');
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    /**
     * Handles updated calendar records.
     */
    public function onRecordUpdated(RecordUpdatedEvent $event): void
    {
        if ($event->moduleName !== self::MODULE_CALENDAR) {
            return;
        }

        try {
            $record = $this->invitationService->findCalendarRecord($event->recordId);
            if ($record === null) {
                return;
            }

            $attendees = $this->invitationService->extractAttendees($record['attendees'] ?? null);
            if (empty($attendees)) {
                return;
            }

            $status = strtolower((string) ($record['status'] ?? ''));
            $action = $status === self::STATUS_CANCELLED ? 'cancel' : 'update';

            $this->invitationService->sendEventInvitations($record, $action);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    /**
     * Handles deleted calendar records.
     */
    public function onRecordDeleted(RecordDeletedEvent $event): void
    {
        if ($event->moduleName !== self::MODULE_CALENDAR) {
            return;
        }

        try {
            $record = $event->snapshot;
            if (empty($record)) {
                return;
            }

            if (!isset($record['id'])) {
                $record['id'] = $event->recordId;
            }

            $attendees = $this->invitationService->extractAttendees($record['attendees'] ?? null);
            if (!empty($attendees)) {
                $this->invitationService->sendEventInvitations($record, 'cancel');
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }
}
