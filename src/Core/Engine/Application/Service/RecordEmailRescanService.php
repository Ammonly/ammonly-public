<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\EngineRecordCompanionActivityRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineRecordCompanionActivityRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;

/**
 * Rescans and associates unlinked emails with contacts, companies, or tickets.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class RecordEmailRescanService
{
    private ?EngineRecordCompanionActivityRepositoryInterface $repository;
    private string $tablePrefix;
    private RecordEmailAccessPolicy $accessPolicy;

    public function __construct(
        PDO|EngineRecordCompanionActivityRepositoryInterface|null $pdo = null,
        ?string $tablePrefix = null,
        ?RecordEmailAccessPolicy $accessPolicy = null,
        ?EngineRecordCompanionActivityRepositoryInterface $repository = null,
    ) {
        $rawPdo = $pdo instanceof PDO ? $pdo : null;
        if ($repository !== null) {
            $this->repository = $repository;
        } elseif ($pdo instanceof EngineRecordCompanionActivityRepositoryInterface) {
            $this->repository = $pdo;
        } else {
            $this->repository = $rawPdo !== null ? new SqlEngineRecordCompanionActivityRepository($rawPdo) : null;
        }
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->accessPolicy = $accessPolicy ?? new RecordEmailAccessPolicy($rawPdo, $this->tablePrefix);
    }

    /**
     * Rescans existing unlinked emails and attaches matching messages to contact, company, or ticket.
     */
    public function rescanEmailsForRecord(
        string $moduleName,
        int $recordId,
        ?PermissionContext $context = null
    ): int {
        if (
            $this->repository === null
            || $context === null
            || !$context->isAuthenticated()
            || !$this->accessPolicy->canAccessTargetRecord($moduleName, $recordId, $context, 'edit')
        ) {
            return 0;
        }

        try {
            $emailsTable = $this->tablePrefix . 'mod_emails_records';

            return match ($moduleName) {
                'contacts'  => $this->rescanEmailsForContact($this->repository, $recordId, $emailsTable, $context),
                'companies' => $this->rescanEmailsForCompany($this->repository, $recordId, $emailsTable, $context),
                'tickets'   => $this->rescanEmailsForTicket($this->repository, $recordId, $emailsTable, $context),
                default     => 0,
            };
        } catch (Exception) {
            return 0;
        }
    }

    private function rescanEmailsForContact(
        EngineRecordCompanionActivityRepositoryInterface $repository,
        int $recordId,
        string $emailsTable,
        ?PermissionContext $context = null,
    ): int {
        $contactsTable = $this->tablePrefix . 'mod_contacts_records';
        $contact = $repository->fetchContactRescanSnapshot($contactsTable, $recordId);
        if ($contact === null) {
            return 0;
        }

        $candidateEmails = array_values(array_filter([
            strtolower(trim((string) ($contact['email'] ?? ''))),
            strtolower(trim((string) ($contact['secondary_email'] ?? ''))),
        ]));
        $companyId = !empty($contact['parent_id']) ? (int) $contact['parent_id'] : null;

        $matchedCount = 0;
        foreach ($candidateEmails as $em) {
            $scopeParams = [];
            $scopeSql = $this->accessPolicy->appendEmailScope($emailsTable, $context, $scopeParams);
            $matchedCount += $repository->linkUnlinkedEmailsToContact(
                $emailsTable,
                $recordId,
                $companyId,
                $em,
                $scopeSql,
                $scopeParams
            );
        }

        return $matchedCount;
    }

    private function rescanEmailsForCompany(
        EngineRecordCompanionActivityRepositoryInterface $repository,
        int $recordId,
        string $emailsTable,
        ?PermissionContext $context = null,
    ): int {
        $companiesTable = $this->tablePrefix . 'mod_companies_records';
        $contactsTable = $this->tablePrefix . 'mod_contacts_records';
        $candidateEmails = $repository->fetchCompanyCandidateEmails($companiesTable, $contactsTable, $recordId);
        if ($candidateEmails === null) {
            return 0;
        }

        $matchedCount = 0;
        foreach ($candidateEmails as $em) {
            $scopeParams = [];
            $scopeSql = $this->accessPolicy->appendEmailScope($emailsTable, $context, $scopeParams);
            $matchedCount += $repository->linkUnlinkedEmailsToCompany(
                $emailsTable,
                $recordId,
                $em,
                $scopeSql,
                $scopeParams
            );
        }

        return $matchedCount;
    }

    private function rescanEmailsForTicket(
        EngineRecordCompanionActivityRepositoryInterface $repository,
        int $recordId,
        string $emailsTable,
        ?PermissionContext $context = null,
    ): int {
        $ticketsTable = $this->tablePrefix . 'mod_tickets_records';
        $ticket = $repository->fetchTicketRescanSnapshot($ticketsTable, $recordId);
        $ticketNo = is_array($ticket) ? trim((string) ($ticket['ticket_no'] ?? '')) : '';
        if ($ticket === null || $ticketNo === '') {
            return 0;
        }

        $companyId = !empty($ticket['company_id']) ? (int) $ticket['company_id'] : null;
        $scopeParams = [];
        $scopeSql = $this->accessPolicy->appendEmailScope($emailsTable, $context, $scopeParams);

        return $repository->linkUnlinkedEmailsToTicket(
            $emailsTable,
            $recordId,
            $companyId,
            $ticketNo,
            $scopeSql,
            $scopeParams
        );
    }
}
