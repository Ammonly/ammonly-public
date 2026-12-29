<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Application\Listener;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Event\RecordCreatedEvent;
use App\Core\Engine\Domain\Event\RecordDeletedEvent;
use App\Core\Engine\Domain\Event\RecordUpdatedEvent;
use App\Modules\Workspace\Desk\Dav\Application\Service\DavQueueDispatcher;

/**
 * PSR-14 Record Event Listener for DAV Synchronization.
 *
 * Enqueues asynchronous DAV push tasks strictly for the verified record owner's DAV account,
 * preventing cross-user calendar/contact/ticket overwrite when edited by co-owners or admins.
 *
 * @package App\Modules\Workspace\Desk\Dav\Application\Listener
 */
final readonly class DavSyncRecordListener
{
    private const string MODULE_CALENDAR = 'calendar';
    private const string MODULE_CONTACTS = 'contacts';
    private const string MODULE_TICKETS = 'tickets';
    private const array SUPPORTED_MODULES = [
        self::MODULE_CALENDAR,
        self::MODULE_CONTACTS,
        self::MODULE_TICKETS,
    ];

    public function __construct(
        private DavQueueDispatcher $dispatcher
    ) {
    }

    public function onRecordCreated(RecordCreatedEvent $event): void
    {
        if (!in_array($event->moduleName, self::SUPPORTED_MODULES, true) || $event->recordId <= 0) {
            return;
        }

        $ownerId = (int) ($event->payload['owner'] ?? 0);
        if ($ownerId <= 0) {
            $ownerId = $this->dispatcher->resolveRecordOwnerId($event->moduleName, $event->recordId);
        }
        if ($ownerId <= 0) {
            return;
        }

        $this->dispatchForOwner($event->moduleName, $event->recordId, 'create', $ownerId, $event->payload);
    }

    public function onRecordUpdated(RecordUpdatedEvent $event): void
    {
        if (!in_array($event->moduleName, self::SUPPORTED_MODULES, true) || $event->recordId <= 0) {
            return;
        }

        $ownerId = $this->dispatcher->resolveRecordOwnerId($event->moduleName, $event->recordId);
        if ($ownerId <= 0 && is_array($event->diff['owner'] ?? null)) {
            $ownerId = (int) ($event->diff['owner']['new'] ?? 0);
        }
        if ($ownerId <= 0) {
            return;
        }

        $this->dispatchForOwner($event->moduleName, $event->recordId, 'update', $ownerId, $event->diff);
    }

    public function onRecordDeleted(RecordDeletedEvent $event): void
    {
        if (!in_array($event->moduleName, self::SUPPORTED_MODULES, true) || $event->recordId <= 0) {
            return;
        }

        $ownerId = (int) ($event->snapshot['owner'] ?? 0);
        if ($ownerId <= 0) {
            return;
        }

        $this->dispatchForOwner($event->moduleName, $event->recordId, 'delete', $ownerId, $event->snapshot);
    }

    /** @param array<string, mixed> $snapshot */
    private function dispatchForOwner(
        string $moduleName,
        int $recordId,
        string $action,
        int $ownerId,
        array $snapshot
    ): void {
        if ($moduleName === self::MODULE_CALENDAR) {
            $this->dispatcher->dispatchCalendarPush($recordId, $action, $ownerId, $snapshot);
        } elseif ($moduleName === self::MODULE_CONTACTS) {
            $this->dispatcher->dispatchContactPush($recordId, $action, $ownerId, $snapshot);
        }
    }
}
