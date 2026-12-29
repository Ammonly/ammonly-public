<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for workflow ticket creation, contact lookup, and prefix numbering.
 *
 * @package App\Modules\Panel\Automation\Workflows\Domain\Repository
 */
interface WorkflowTicketActionRepositoryInterface
{
    /**
     * Finds a contact row by email address.
     *
     * @return array<string, mixed>|null
     */
    public function findContactByEmail(string $email): ?array;

    /**
     * Resolves linked company ID from `rel_companies_contacts_records` when present.
     */
    public function findLinkedCompanyIdForContact(int $contactId): ?int;

    /**
     * Updates contact and company association on an email record.
     */
    public function linkContactAndCompanyToEmail(int $emailId, int $contactId, ?int $companyId): void;

    /**
     * Inserts a new ticket record and returns its primary key.
     */
    public function createTicketRecord(string $ticketNo, string $subject, ?int $companyId, string $description): int;

    /**
     * Links a requester contact to a newly created ticket.
     */
    public function linkRequesterContactToTicket(int $ticketId, int $contactId): void;

    /**
     * Updates `ticket_id` on an email record.
     */
    public function linkTicketToEmail(int $emailId, int $ticketId): void;

    /**
     * Atomically increments and returns the active prefix sequence configuration for a module machine name.
     *
     * @return array{prefix: string, leading_zeros: int, pattern: string, current_number: int}|null
     */
    public function claimNextModulePrefixSequence(string $moduleName): ?array;
}
