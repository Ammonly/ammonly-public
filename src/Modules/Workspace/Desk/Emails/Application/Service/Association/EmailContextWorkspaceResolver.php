<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Association;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Identity\Structure\Application\Service\OrganizationDomainService;
use App\Modules\Workspace\Desk\Emails\Application\Contract\EmailContextWorkspaceResolverInterface;
use PDO;

/**
 * Enterprise Email Context Workspace Entity Resolver across registered tiers.
 *
 * Coordinates Workspace entity discovery (Company, Partner, Contact, Ticket, Task, Contract, Project, Opportunity)
 * by delegating to specialized party, process, search, and sender classification services.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service\Association
 */
final readonly class EmailContextWorkspaceResolver implements EmailContextWorkspaceResolverInterface
{
    private EmailContextPartyResolver $partyResolver;
    private EmailContextProcessResolver $processResolver;
    private EmailCandidateSearchService $searchService;
    private EmailSenderClassifier $senderClassifier;
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        ?EmailContextPartyResolver $partyResolver = null,
        ?EmailContextProcessResolver $processResolver = null,
        ?EmailSenderClassifier $senderClassifier = null,
        ?EmailCandidateSearchService $searchService = null,
        ?PermissionGuard $permissionGuard = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->partyResolver = $partyResolver ?? new EmailContextPartyResolver($this->pdo, $this->tablePrefix);
        $this->processResolver = $processResolver ?? new EmailContextProcessResolver($this->pdo, $this->tablePrefix);
        $this->searchService = $searchService
            ?? new EmailCandidateSearchService($this->pdo, $this->tablePrefix, $permissionGuard);
        $this->senderClassifier = $senderClassifier ?? new EmailSenderClassifier(
            $this->pdo,
            $this->tablePrefix,
            $this->partyResolver
        );
    }

    public function resolveContact(array $addresses): ?array
    {
        return $this->partyResolver->resolveContact($addresses);
    }

    public function resolveCompany(?int $contactId, array $allAddresses): ?array
    {
        return $this->partyResolver->resolveCompany($contactId, $allAddresses);
    }

    public function resolvePartner(array $allAddresses): ?array
    {
        return $this->partyResolver->resolvePartner($allAddresses);
    }

    public function resolveCompanyByDomains(array $domains): ?array
    {
        return $this->partyResolver->resolveCompanyByDomains($domains);
    }

    public function resolvePartnerByDomains(array $domains): ?array
    {
        return $this->partyResolver->resolvePartnerByDomains($domains);
    }

    public function resolveSubprocess(string $subject, string $textBody, ?int $companyId): ?array
    {
        return $this->processResolver->resolveSubprocess($subject, $textBody, $companyId);
    }

    public function resolveProcess(
        ?array $subprocess,
        ?int $companyId,
        string $subject = '',
        string $textBody = ''
    ): ?array {
        return $this->processResolver->resolveProcess($subprocess, $companyId, $subject, $textBody);
    }

    public function searchCandidates(
        string $type,
        string $query,
        int $limit = 8,
        ?PermissionContext $context = null,
    ): array {
        return $this->searchService->search($type, $query, $limit, $context);
    }

    public function fetchCompanyRecord(int $id): ?array
    {
        return $this->partyResolver->fetchCompanyRecord($id);
    }

    public function fetchPartnerRecord(int $id): ?array
    {
        return $this->partyResolver->fetchPartnerRecord($id);
    }

    public function fetchContactRecord(int $id): ?array
    {
        return $this->partyResolver->fetchContactRecord($id);
    }

    public function fetchTicketRecord(int $id): ?array
    {
        return $this->processResolver->fetchTicketRecord($id);
    }

    public function fetchTaskRecord(int $id): ?array
    {
        return $this->processResolver->fetchTaskRecord($id);
    }

    public function fetchProjectRecord(int $id): ?array
    {
        return $this->processResolver->fetchProjectRecord($id);
    }

    public function fetchContractRecord(int $id): ?array
    {
        return $this->processResolver->fetchContractRecord($id);
    }

    public function fetchOpportunityRecord(int $id): ?array
    {
        return $this->processResolver->fetchOpportunityRecord($id);
    }

    public function classifySender(string $fromEmail, ?OrganizationDomainService $domainService = null): array
    {
        return $this->senderClassifier->classifySender($fromEmail, $domainService);
    }
}
