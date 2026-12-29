<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Dav\Domain\Repository\DavAccountAndQueueRepositoryInterface;
use App\Modules\Workspace\Desk\Dav\Infrastructure\Repository\SqlDavAccountAndQueueRepository;
use PDO;

/**
 * DAV Queue Job Dispatcher across tiers.
 *
 * Enqueues asynchronous push jobs into the background task queue table.
 */
final readonly class DavQueueDispatcher
{
    public const string JOB_CALENDAR_PUSH = 'dav_push_calendar';
    public const string JOB_CONTACT_PUSH = 'dav_push_contact';
    public const string JOB_TICKET_PUSH = 'dav_push_ticket';

    private DavAccountAndQueueRepositoryInterface $repository;

    public function __construct(
        PDO|DavAccountAndQueueRepositoryInterface $source,
        ?string $tablePrefix = null,
    ) {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->repository = $source instanceof DavAccountAndQueueRepositoryInterface
            ? $source
            : new SqlDavAccountAndQueueRepository($source, $prefix);
    }

    /**
     * Resolves the persisted owner user ID for an active DAV-synced record (`special_access = 1`).
     */
    public function resolveRecordOwnerId(string $moduleName, int $recordId): int
    {
        return $this->repository->resolveActiveRecordOwnerId($moduleName, $recordId);
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public function dispatchCalendarPush(
        int $calendarId,
        string $action,
        int $userId = 1,
        array $snapshot = []
    ): int {
        $label = sprintf('DAV Calendar Push [%s] #%d', strtoupper($action), $calendarId);
        $payload = [
            'entity_id' => $calendarId,
            'action' => $action,
            'module' => 'calendar',
            'user_id' => $userId,
            'snapshot' => $snapshot,
        ];

        return $this->enqueueJob(self::JOB_CALENDAR_PUSH, $label, $payload, $userId);
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public function dispatchContactPush(
        int $contactId,
        string $action,
        int $userId = 1,
        array $snapshot = []
    ): int {
        $label = sprintf('DAV Contact Push [%s] #%d', strtoupper($action), $contactId);
        $payload = [
            'entity_id' => $contactId,
            'action' => $action,
            'module' => 'contacts',
            'user_id' => $userId,
            'snapshot' => $snapshot,
        ];

        return $this->enqueueJob(self::JOB_CONTACT_PUSH, $label, $payload, $userId);
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public function dispatchTicketPush(
        int $ticketId,
        string $action,
        int $userId = 1,
        array $snapshot = []
    ): int {
        $label = sprintf('DAV Ticket VTODO Push [%s] #%d', strtoupper($action), $ticketId);
        $payload = [
            'entity_id' => $ticketId,
            'action' => $action,
            'module' => 'tickets',
            'user_id' => $userId,
            'snapshot' => $snapshot,
        ];

        return $this->enqueueJob(self::JOB_TICKET_PUSH, $label, $payload, $userId);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function enqueueJob(string $jobType, string $label, array $payload, int $userId): int
    {
        $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return $this->repository->enqueuePushJob($jobType, $label, $payloadJson, $userId);
    }
}
