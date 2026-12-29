<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Service\Dag;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\SqlNumberingPrefixRepository;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionContext;
use App\Modules\Panel\Automation\Workflows\Domain\Repository\WorkflowTicketActionRepositoryInterface;
use App\Modules\Panel\Automation\Workflows\Infrastructure\Repository\SqlWorkflowTicketActionRepository;
use PDO;

/**
 * Handles workflow ticket generation, contact lookup, and company association actions,
 * delegating autonumber formatting to `SqlNumberingPrefixRepository` (`#34`).
 */
final readonly class WorkflowTicketActionHandler
{
    private const string MODULE_EMAILS = 'emails';
    private const string MODULE_TICKETS = 'tickets';

    private ?WorkflowTicketActionRepositoryInterface $repository;
    private ?PDO $pdo;
    private ?string $tablePrefix;

    public function __construct(
        WorkflowTicketActionRepositoryInterface|PDO|null $pdo = null,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix;
        if ($pdo instanceof WorkflowTicketActionRepositoryInterface) {
            $this->repository = $pdo;
            $this->pdo = null;
        } elseif ($pdo instanceof PDO) {
            $this->repository = new SqlWorkflowTicketActionRepository($pdo, $tablePrefix);
            $this->pdo = $pdo;
        } else {
            $this->repository = null;
            $this->pdo = null;
        }
    }

    /**
     * Looks up contact and associated company by sender email address.
     */
    public function executeActionLookupContact(WorkflowExecutionContext $execContext): WorkflowExecutionContext
    {
        $fromEmail = (string) ($execContext->currentData['from_email'] ?? '');
        if ($fromEmail === '' || $this->repository === null) {
            return $execContext;
        }

        $contact = $this->repository->findContactByEmail($fromEmail);
        if ($contact === null) {
            return $execContext;
        }

        $contactId = (int) $contact['id'];
        $contactName = trim(($contact['first_name'] ?? '') . ' ' . ($contact['last_name'] ?? ''));
        $directCompanyId = (int) ($contact['company_id'] ?? 0);
        $linkedCompanyId = $this->repository->findLinkedCompanyIdForContact($contactId);
        $companyId = $linkedCompanyId ?? ($directCompanyId > 0 ? $directCompanyId : null);

        if (
            !$execContext->dryRun
            && $execContext->recordId !== null
            && $execContext->moduleName === self::MODULE_EMAILS
        ) {
            $this->repository->linkContactAndCompanyToEmail($execContext->recordId, $contactId, $companyId);
        }

        $updates = [
            'contact_id'   => $contactId,
            'contact_name' => $contactName,
        ];
        if ($companyId !== null) {
            $updates['company_id'] = $companyId;
        }

        return $execContext->withCurrentData(array_merge($execContext->currentData, $updates));
    }

    /**
     * Creates a new Helpdesk/CRM ticket with atomic `#34` prefix sequence number.
     */
    public function executeActionCreateTicket(WorkflowExecutionContext $execContext): WorkflowExecutionContext
    {
        if ($this->repository === null || $execContext->dryRun) {
            return $execContext;
        }

        $ticketNo = $this->generateTicketNumber();
        $subject = (string) ($execContext->currentData['subject'] ?? 'New Helpdesk Ticket');
        $rawHtml = $execContext->currentData['body_html'] ?? null;
        $desc = is_string($rawHtml) && $rawHtml !== ''
            ? HtmlSanitizerService::sanitize($rawHtml)
            : (string) ($execContext->currentData['body_text'] ?? '');
        $rawCompanyId = (int) ($execContext->currentData['company_id'] ?? 0);
        $companyId = $rawCompanyId > 0 ? $rawCompanyId : null;
        $contactId = isset($execContext->currentData['contact_id'])
            ? (int) $execContext->currentData['contact_id']
            : null;

        $newTicketId = $this->repository->createTicketRecord($ticketNo, $subject, $companyId, $desc);
        if ($contactId !== null) {
            $this->repository->linkRequesterContactToTicket($newTicketId, $contactId);
        }

        if ($execContext->recordId !== null && $execContext->moduleName === self::MODULE_EMAILS) {
            $this->repository->linkTicketToEmail($execContext->recordId, $newTicketId);
        }

        return $execContext->withCurrentData(array_merge($execContext->currentData, [
            'ticket_id' => $newTicketId,
            'ticket_no' => $ticketNo,
        ]));
    }

    /**
     * Atomically generates the next sequential ticket code from `#34 system_prefixes`.
     */
    public function generateTicketNumber(): string
    {
        if ($this->repository === null) {
            return SqlNumberingPrefixRepository::formatSampleNumber(
                self::MODULE_TICKETS,
                $this->pdo,
                $this->tablePrefix
            );
        }

        $seqData = $this->repository->claimNextModulePrefixSequence(self::MODULE_TICKETS);
        if ($seqData !== null) {
            return SqlNumberingPrefixRepository::formatSequenceFromRow($seqData);
        }

        $prefix = $this->tablePrefix ?? AppTier::workspace()->prefix();

        return SqlNumberingPrefixRepository::allocateNextNumberForModule(
            self::MODULE_TICKETS,
            $this->pdo,
            $prefix,
            $prefix . 'mod_tickets_records'
        );
    }
}
