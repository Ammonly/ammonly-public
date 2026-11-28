<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dav\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * DAV Queue Job Dispatcher across tiers (p_, h_, c_, s_).
 *
 * Enqueues asynchronous push jobs into the background task queue table.
 *
 * @package App\Modules\Dav\Application\Service
 */
final readonly class DavQueueDispatcher
{
    public const string JOB_CALENDAR_PUSH = 'dav_push_calendar';
    public const string JOB_CONTACT_PUSH = 'dav_push_contact';
    public const string JOB_TICKET_PUSH = 'dav_push_ticket';

    private const array SUPPORTED_OWNER_MODULES = ['calendar', 'contacts', 'tickets'];

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * Resolves the persisted owner user ID for an active DAV-synced record (`special_access = 1`).
     */
    public function resolveRecordOwnerId(string $moduleName, int $recordId): int
    {
        if ($recordId <= 0 || !in_array($moduleName, self::SUPPORTED_OWNER_MODULES, true)) {
            return 0;
        }

        try {
            $table = $this->tablePrefix . 'mod_' . $moduleName . '_records';
            $stmt = $this->pdo->prepare(sprintf(
                'SELECT `owner` FROM `%s` WHERE `id` = :id AND `special_access` = 1 LIMIT 1',
                $table
            ));
            $stmt->execute([':id' => $recordId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? max(0, (int) ($row['owner'] ?? 0)) : 0;
        } catch (PDOException) {
            return 0;
        }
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
        $table = $this->tablePrefix . 'mod_queue_records';
        $sql = sprintf(
            'INSERT INTO `%s` (`job_type`, `label`, `status`, `payload`, `total_items`, `created_by`, `owner`) '
            . 'VALUES (:job_type, :label, \'pending\', :payload, 1, :created_by, :owner)',
            $table
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':job_type' => $jobType,
            ':label' => $label,
            ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ':created_by' => $userId > 0 ? $userId : 1,
            ':owner' => $userId > 0 ? $userId : 1,
        ]);

        return (int) $this->pdo->lastInsertId();
    }
}
