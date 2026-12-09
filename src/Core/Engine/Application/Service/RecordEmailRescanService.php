<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * Rescans and associates unlinked emails with contacts, companies, or tickets.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class RecordEmailRescanService
{
    private string $tablePrefix;
    private RecordEmailAccessPolicy $accessPolicy;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?RecordEmailAccessPolicy $accessPolicy = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->accessPolicy = $accessPolicy ?? new RecordEmailAccessPolicy($this->pdo, $this->tablePrefix);
    }

    /**
     * Rescans existing unlinked emails and attaches matching messages to contact, company, or ticket.
     *
     * @param string                 $moduleName Target module machine name ('contacts', 'companies', 'tickets').
     * @param int                    $recordId   Target record ID.
     * @param PermissionContext|null $context    Active security context for mailbox/owner scoping.
     * @return int Number of matched and linked messages.
     */
    public function rescanEmailsForRecord(
        string $moduleName,
        int $recordId,
        ?PermissionContext $context = null
    ): int {
        if (
            $this->pdo === null
            || $context === null
            || !$context->isAuthenticated()
            || !$this->accessPolicy->canAccessTargetRecord($moduleName, $recordId, $context, 'edit')
        ) {
            return 0;
        }

        try {
            $emailsTable = $this->tablePrefix . 'mod_emails_records';
            return match ($moduleName) {
                'contacts'  => $this->rescanEmailsForContact($recordId, $emailsTable, $context),
                'companies' => $this->rescanEmailsForCompany($recordId, $emailsTable, $context),
                'tickets'   => $this->rescanEmailsForTicket($recordId, $emailsTable, $context),
                default     => 0,
            };
        } catch (\Exception) {
            return 0;
        }
    }

    /**
     * Rescans unlinked emails matching contact email addresses.
     */
    private function rescanEmailsForContact(
        int $recordId,
        string $emailsTable,
        ?PermissionContext $context = null
    ): int {
        if ($this->pdo === null) {
            return 0;
        }

        $contactsTable = $this->tablePrefix . 'mod_contacts_records';
        $stmt = $this->pdo->prepare(
            "SELECT id, email, secondary_email, parent_id FROM `{$contactsTable}` WHERE id = :id LIMIT 1"
        );
        $stmt->execute([':id' => $recordId]);
        $contact = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($contact === false) {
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
            $updSql = "UPDATE `{$emailsTable}` SET contact_id = :cid, "
                . 'company_id = COALESCE(company_id, :coid) '
                . 'WHERE (`from_email` = :em OR `to_email` LIKE :em_like) '
                . "AND (`contact_id` IS NULL OR `contact_id` = 0){$scopeSql}";
            $updStmt = $this->pdo->prepare($updSql);
            $updStmt->execute(array_merge([
                ':cid'     => $recordId,
                ':coid'    => $companyId,
                ':em'      => $em,
                ':em_like' => SqlParameterSanitizer::likeContains($em),
            ], $scopeParams));
            $matchedCount += $updStmt->rowCount();
        }

        return $matchedCount;
    }

    /**
     * Rescans unlinked emails matching company and child contacts email addresses.
     */
    private function rescanEmailsForCompany(
        int $recordId,
        string $emailsTable,
        ?PermissionContext $context = null
    ): int {
        if ($this->pdo === null) {
            return 0;
        }

        $companiesTable = $this->tablePrefix . 'mod_companies_records';
        $stmt = $this->pdo->prepare(
            "SELECT id, email, secondary_email FROM `{$companiesTable}` WHERE id = :id LIMIT 1"
        );
        $stmt->execute([':id' => $recordId]);
        $company = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($company === false) {
            return 0;
        }

        $candidateEmails = $this->collectCompanyCandidateEmails($recordId, $company);

        $matchedCount = 0;
        foreach ($candidateEmails as $em) {
            $scopeParams = [];
            $scopeSql = $this->accessPolicy->appendEmailScope($emailsTable, $context, $scopeParams);
            $updSql = "UPDATE `{$emailsTable}` SET company_id = :coid "
                . 'WHERE (`from_email` = :em OR `to_email` LIKE :em_like) '
                . "AND (`company_id` IS NULL OR `company_id` = 0){$scopeSql}";
            $updStmt = $this->pdo->prepare($updSql);
            $updStmt->execute(array_merge([
                ':coid'    => $recordId,
                ':em'      => $em,
                ':em_like' => SqlParameterSanitizer::likeContains($em),
            ], $scopeParams));
            $matchedCount += $updStmt->rowCount();
        }

        return $matchedCount;
    }

    /**
     * @param array<string, mixed> $company
     * @return array<int, string>
     */
    private function collectCompanyCandidateEmails(int $recordId, array $company): array
    {
        if ($this->pdo === null) {
            return [];
        }

        $candidateEmails = array_values(array_filter([
            strtolower(trim((string) ($company['email'] ?? ''))),
            strtolower(trim((string) ($company['secondary_email'] ?? ''))),
        ]));

        $contactsTable = $this->tablePrefix . 'mod_contacts_records';
        $cStmt = $this->pdo->prepare("SELECT email, secondary_email FROM `{$contactsTable}` WHERE parent_id = :cid");
        $cStmt->execute([':cid' => $recordId]);
        while ($cRow = $cStmt->fetch(PDO::FETCH_ASSOC)) {
            if (!empty($cRow['email'])) {
                $candidateEmails[] = strtolower(trim((string) $cRow['email']));
            }
            if (!empty($cRow['secondary_email'])) {
                $candidateEmails[] = strtolower(trim((string) $cRow['secondary_email']));
            }
        }

        return array_values(array_unique($candidateEmails));
    }

    /**
     * Rescans unlinked emails matching ticket number in subject or body.
     */
    private function rescanEmailsForTicket(
        int $recordId,
        string $emailsTable,
        ?PermissionContext $context = null
    ): int {
        if ($this->pdo === null) {
            return 0;
        }

        $ticketsTable = $this->tablePrefix . 'mod_tickets_records';
        $stmt = $this->pdo->prepare(
            "SELECT id, ticket_no, company_id FROM `{$ticketsTable}` WHERE id = :id LIMIT 1"
        );
        $stmt->execute([':id' => $recordId]);
        $ticket = $stmt->fetch(PDO::FETCH_ASSOC);
        $ticketNo = is_array($ticket) ? trim((string) ($ticket['ticket_no'] ?? '')) : '';
        if ($ticketNo === '') {
            return 0;
        }

        $companyId = !empty($ticket['company_id']) ? (int) $ticket['company_id'] : null;
        $scopeParams = [];
        $scopeSql = $this->accessPolicy->appendEmailScope($emailsTable, $context, $scopeParams);

        $updSql = "UPDATE `{$emailsTable}` SET ticket_id = :tid, "
            . 'company_id = COALESCE(company_id, :coid) '
            . 'WHERE (`subject` LIKE :tno_like1 OR `body_text` LIKE :tno_like2) '
            . "AND (`ticket_id` IS NULL OR `ticket_id` = 0){$scopeSql}";
        $updStmt = $this->pdo->prepare($updSql);
        $updStmt->execute(array_merge([
            ':tid'       => $recordId,
            ':coid'      => $companyId,
            ':tno_like1' => SqlParameterSanitizer::likeContains($ticketNo),
            ':tno_like2' => SqlParameterSanitizer::likeContains($ticketNo),
        ], $scopeParams));

        return $updStmt->rowCount();
    }
}
