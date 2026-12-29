<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for record-linked activity queries: mailbox visibility probes,
 * unlinked email rescan association, related work-time entries, and chunked record label loading.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface EngineRecordCompanionActivityRepositoryInterface
{
    /**
     * Verifies whether an active (`special_access = 1`) mailbox record matches the actor scope predicate.
     *
     * @param array<string, mixed> $params
     */
    public function isScopedMailboxAccessible(
        string $mboxTable,
        int $mailboxId,
        string $scopeSql,
        array $params,
    ): bool;

    /**
     * Fetches a contact email & parent company snapshot (`id`, `email`, `secondary_email`, `parent_id`).
     *
     * @return array<string, mixed>|null
     */
    public function fetchContactRescanSnapshot(string $contactsTable, int $recordId): ?array;

    /**
     * Associates unlinked emails matching `$email` with a contact and optional parent company.
     *
     * @param array<string, mixed> $scopeParams
     */
    public function linkUnlinkedEmailsToContact(
        string $emailsTable,
        int $contactId,
        ?int $companyId,
        string $email,
        string $scopeSql,
        array $scopeParams,
    ): int;

    /**
     * Collects deduplicated lowercased email addresses for a company and its child contacts (`null` if missing).
     *
     * @return list<string>|null
     */
    public function fetchCompanyCandidateEmails(
        string $companiesTable,
        string $contactsTable,
        int $recordId,
    ): ?array;

    /**
     * Associates unlinked emails matching `$email` with a company record.
     *
     * @param array<string, mixed> $scopeParams
     */
    public function linkUnlinkedEmailsToCompany(
        string $emailsTable,
        int $companyId,
        string $email,
        string $scopeSql,
        array $scopeParams,
    ): int;

    /**
     * Fetches a ticket number and company snapshot (`id`, `ticket_no`, `company_id`) for email rescan matching.
     *
     * @return array<string, mixed>|null
     */
    public function fetchTicketRescanSnapshot(string $ticketsTable, int $recordId): ?array;

    /**
     * Associates unlinked emails whose subject or body contains `$ticketNo` with a ticket record.
     *
     * @param array<string, mixed> $scopeParams
     */
    public function linkUnlinkedEmailsToTicket(
        string $emailsTable,
        int $ticketId,
        ?int $companyId,
        string $ticketNo,
        string $scopeSql,
        array $scopeParams,
    ): int;

    /**
     * Queries work-time records related to a parent entity joined with owner usernames (`null` on DB failure).
     *
     * @param array<string, mixed> $wtParams
     * @return list<array<string, mixed>>|null
     */
    public function fetchRelatedWorkTimeRows(
        string $wtTable,
        string $usersTable,
        string $whereClause,
        array $wtParams,
        int $limit,
    ): ?array;

    /**
     * Executes a single chunked `IN (?)` batch query for record display label resolution.
     *
     * @param list<string> $chunk
     * @param list<mixed>  $scopeParams
     * @return list<array<string, mixed>>
     */
    public function fetchChunkedRecordLabelRows(
        string $sqlHead,
        string $scopeSql,
        array $chunk,
        array $scopeParams,
    ): array;
}
