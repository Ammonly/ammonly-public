<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Structure\Application\Service\OrganizationDomainService;

/**
 * Interface for CRM Entity Context Resolver.
 *
 * Defines methods for resolving, querying, and fetching related CRM entities
 * (Company, Partner, Contact, Project, Task, Ticket, Contract, Opportunity)
 * for incoming and outgoing email messages.
 *
 * @package App\Modules\Mail\Application\Contract
 */
interface EmailContextCrmResolverInterface
{
    /**
     * Resolves contact matching any of the candidate email addresses.
     *
     * @param array<string> $addresses Candidate email addresses.
     * @return array{id: int, name: string, email: string, url: string}|null
     */
    public function resolveContact(array $addresses): ?array;

    /**
     * Resolves company matching via contact relationship, domain match, or exact email address.
     *
     * @param int|null      $contactId    Resolved contact ID.
     * @param array<string> $allAddresses Candidate email addresses.
     * @return array{id: int, name: string, url: string, match_reason?: string}|null
     */
    public function resolveCompany(?int $contactId, array $allAddresses): ?array;

    /**
     * Resolves partner matching domain from candidate email addresses or direct partner email.
     *
     * @param array<string> $allAddresses Candidate email addresses.
     * @return array{id: int, name: string, email: string, url: string}|null
     */
    public function resolvePartner(array $allAddresses): ?array;

    /**
     * Resolves company by internet domains matching company domains field.
     *
     * @param list<string> $domains List of clean domain strings.
     * @return array{id: int, name: string, url: string}|null
     */
    public function resolveCompanyByDomains(array $domains): ?array;

    /**
     * Resolves partner by internet domains matching partner domains field.
     *
     * @param list<string> $domains List of clean domain strings.
     * @return array{id: int, name: string, email: string, url: string}|null
     */
    public function resolvePartnerByDomains(array $domains): ?array;

    /**
     * Resolves subprocess (Ticket or Task) from email subject, body, or company relationship.
     *
     * @param string   $subject   Email subject.
     * @param string   $textBody  Email plain text body.
     * @param int|null $companyId Resolved company ID (if any).
     * @return array{id: int, type: string, name: string, url: string, contract_id?: ?int, project_id?: ?int}|null
     */
    public function resolveSubprocess(string $subject, string $textBody, ?int $companyId): ?array;

    /**
     * Resolves main process (Project, Contract, or Opportunity) from subprocess, subject, or company.
     *
     * @param array<string, mixed>|null $subprocess Resolved subprocess (if any).
     * @param int|null                  $companyId  Resolved company ID (if any).
     * @param string                    $subject    Email subject.
     * @param string                    $textBody   Email plain text body.
     * @return array{id: int, type: string, name: string, url: string}|null
     */
    public function resolveProcess(
        ?array $subprocess,
        ?int $companyId,
        string $subject,
        string $textBody
    ): ?array;

    /**
     * Searches candidates of a given CRM type matching user query.
     *
     * @param string                 $type    Entity type ('contact', 'company', 'partner', 'project', etc.).
     * @param string                 $query   User search string.
     * @param int                    $limit   Max returned records.
     * @param PermissionContext|null $context Per-request permission context.
     * @return list<array{id: int, name: string, subtext: string, type: string}>
     */
    public function searchCandidates(
        string $type,
        string $query,
        int $limit = 8,
        ?PermissionContext $context = null,
    ): array;

    /**
     * Fetches company record by primary key.
     *
     * @param int $id Company record ID.
     * @return array{id: int, name: string, url: string}|null
     */
    public function fetchCompanyRecord(int $id): ?array;

    /**
     * Fetches partner record by primary key.
     *
     * @param int $id Partner record ID.
     * @return array{id: int, name: string, email: string, url: string}|null
     */
    public function fetchPartnerRecord(int $id): ?array;

    /**
     * Fetches contact record by primary key.
     *
     * @param int $id Contact record ID.
     * @return array{id: int, name: string, email: string, url: string}|null
     */
    public function fetchContactRecord(int $id): ?array;

    /**
     * Fetches ticket record by primary key.
     *
     * @param int $id Ticket record ID.
     * @return array{id: int, type: string, name: string, url: string, contract_id: ?int, project_id: ?int}|null
     */
    public function fetchTicketRecord(int $id): ?array;

    /**
     * Fetches project task record by primary key.
     *
     * @param int $id Task record ID.
     * @return array{id: int, type: string, name: string, url: string, project_id: ?int, contract_id: ?int}|null
     */
    public function fetchTaskRecord(int $id): ?array;

    /**
     * Fetches project record by primary key.
     *
     * @param int $id Project record ID.
     * @return array{id: int, type: string, name: string, url: string}|null
     */
    public function fetchProjectRecord(int $id): ?array;

    /**
     * Fetches contract record by primary key.
     *
     * @param int $id Contract record ID.
     * @return array{id: int, type: string, name: string, url: string}|null
     */
    public function fetchContractRecord(int $id): ?array;

    /**
     * Fetches opportunity record by primary key.
     *
     * @param int $id Opportunity record ID.
     * @return array{id: int, type: string, name: string, url: string}|null
     */
    public function fetchOpportunityRecord(int $id): ?array;

    /**
     * Classifies email sender against internal organization domains and known CRM entities.
     *
     * @param string $fromEmail Sender email address.
     * @param OrganizationDomainService|null $domainService Optional domain service.
     * @return array{is_internal: bool, is_known: bool, type: string, type_label: string, name: string|null}
     */
    public function classifySender(
        string $fromEmail,
        ?OrganizationDomainService $domainService = null
    ): array;
}
