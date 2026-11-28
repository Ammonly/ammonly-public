<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for ticket-linked email correspondence synchronization between CRM and Helpdesk.
 *
 * @package App\Core\Sync\Domain\Repository
 */
interface TicketEmailSyncRepositoryInterface
{
    /**
     * Fetches a CRM email record by primary key.
     *
     * @return array<string, mixed>|null
     */
    public function findCrmEmailById(int $crmEmailId): ?array;

    /**
     * Lists sync-enabled available CRM email IDs linked to a CRM ticket.
     *
     * @return list<int>
     */
    public function findSyncEnabledCrmEmailIdsByTicket(int $crmTicketId): array;

    /**
     * Resolves mapped Helpdesk ticket ID from `p_core_sync_identity_map` when available.
     */
    public function findHelpdeskTicketIdFromIdentityMap(int $crmTicketId): ?int;

    /**
     * Upserts a Helpdesk email record linked to `crm_email_id` and returns its Helpdesk primary key.
     *
     * @param array<string, mixed> $crmEmail
     */
    public function upsertHelpdeskEmailFromCrm(int $crmEmailId, int $hdTicketId, array $crmEmail): int;
}
