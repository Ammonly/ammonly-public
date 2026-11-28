<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for cross-tier CRM <-> Helpdesk ownership and contact-to-user mapping.
 *
 * @package App\Core\Sync\Domain\Repository
 */
interface SyncIdentityOwnershipRepositoryInterface
{
    /**
     * Resolves the dedicated synchronization system user ID by username across user tables.
     */
    public function findSystemUserIdByUsername(string $username): ?int;

    /**
     * Fetches CRM contact IDs linked to a CRM ticket.
     *
     * @return list<int>
     */
    public function fetchCrmTicketContactIds(int $crmTicketId): array;

    /**
     * Updates Helpdesk ticket owner/co_owners JSON and replaces user co-owner relation rows.
     *
     * @param list<int> $helpdeskUserIds
     */
    public function replaceHelpdeskTicketOwnerAndCoOwners(
        int $helpdeskTicketId,
        int $ownerId,
        string $coOwnersJson,
        array $helpdeskUserIds
    ): void;

    /**
     * Fetches Helpdesk user co-owner IDs assigned to a Helpdesk ticket.
     *
     * @return list<int>
     */
    public function fetchHelpdeskTicketCoOwnerUserIds(int $helpdeskTicketId): array;

    /**
     * Links a CRM contact to a CRM ticket with the specified role (`requester` or `participant`).
     */
    public function linkCrmTicketContact(int $crmTicketId, int $contactId, string $role): void;

    /**
     * Resolves Helpdesk actor entity_id from `p_core_sync_actors` by related CRM contact ID.
     */
    public function findHelpdeskActorEntityIdByContact(int $contactId): ?int;

    /**
     * Fetches a CRM contact row with explicit schema columns by ID.
     *
     * @return array<string, mixed>|null
     */
    public function findCrmContactRow(int $contactId): ?array;

    /**
     * Resolves a Helpdesk user ID by direct `contact_id` reference or matching email address.
     */
    public function findHelpdeskUserIdByContactOrEmail(int $contactId, string $email): ?int;

    /**
     * Resolves a CRM contact ID for a given Helpdesk user ID via sync actors, `contact_id`, or email.
     */
    public function findCrmContactIdForHelpdeskUser(int $helpdeskUserId): ?int;

    /**
     * Resolves full display name for a user across CRM/Helpdesk/Panel user tables.
     */
    public function resolveUserFullName(int $userId, string $fallback): string;
}
