<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for matching inbound email headers and subject prefixes against
 * CRM tickets, contacts, companies, and sender authorization policies.
 */
interface EmailScannerEntityLookupRepositoryInterface
{
    public function loadConfiguredTicketPrefix(): string;

    public function findTicketIdByNumber(string $ticketNo): ?int;

    public function findTicketCompanyId(int $ticketId): ?int;

    public function findTicketContactId(int $ticketId): ?int;

    /**
     * @param array<string> $cleanEmails
     * @return array{id: int, company_id: ?int}|null
     */
    public function findContactWithCompanyByEmails(array $cleanEmails): ?array;

    public function findCompanyIdForContact(int $contactId): ?int;

    /**
     * @param array<string> $cleanEmails
     */
    public function findCompanyIdByEmails(array $cleanEmails): ?int;

    /**
     * Verifies whether a normalized sender email belongs to an active internal user or a party on the target ticket.
     */
    public function isSenderAuthorizedForTicket(int $ticketId, string $cleanEmail): bool;
}
