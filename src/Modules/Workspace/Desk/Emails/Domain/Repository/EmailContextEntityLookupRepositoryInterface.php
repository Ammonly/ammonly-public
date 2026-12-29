<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for resolving CRM party (contact, company, partner) and process
 * (ticket, task, project, contract, opportunity) context entities in Webmail.
 */
interface EmailContextEntityLookupRepositoryInterface
{
    /**
     * @param array<string> $addresses
     * @return array{id: int, name: string, email: string}|null
     */
    public function findContactByEmails(array $addresses): ?array;

    /**
     * @return array{id: int, name: string}|null
     */
    public function findLinkedCompanyForContact(int $contactId): ?array;

    /**
     * @param array<string> $addresses
     * @return array{id: int, name: string, email: string}|null
     */
    public function findPartyByExactEmails(string $partyType, array $addresses): ?array;

    /**
     * @param list<string> $domains
     * @return array{id: int, name: string, email: string, matched_domain: string}|null
     */
    public function findPartyByDomains(string $partyType, array $domains): ?array;

    /**
     * Resolves a single party or process entity row by canonical entity type and primary key.
     *
     * @return array<string, mixed>|null
     */
    public function findEntityRecordById(string $entityType, int $id): ?array;

    /**
     * @return array{id: int, ticket_no: string, subject: string, contract_id: ?int}|null
     */
    public function findLatestCompanyTicket(int $companyId): ?array;

    /**
     * @return array{id: int, type: string, name: string}|null
     */
    public function findLatestCompanyProjectOrContract(int $companyId): ?array;
}
