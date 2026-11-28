<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use Exception;

/**
 * Handles email association, scanning, and contextual linking for CRM records.
 */
final readonly class RecordEmailLinkService
{
    private string $tablePrefix;
    private RecordEmailAccessPolicy $accessPolicy;
    private RecordEmailRescanService $rescanService;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?RecordEmailRescanService $rescanService = null,
        ?PermissionGuard $guard = null,
        ?RecordEmailAccessPolicy $accessPolicy = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->accessPolicy = $accessPolicy
            ?? new RecordEmailAccessPolicy($this->pdo, $this->tablePrefix, $guard ?? new PermissionGuard());
        $this->rescanService = $rescanService
            ?? new RecordEmailRescanService($this->pdo, $this->tablePrefix, $this->accessPolicy);
    }

    /**
     * Fetches email records linked to a specific record (tickets, contacts, companies).
     *
     * @return array<int, array<string, mixed>> List of linked email records.
     */
    public function fetchLinkedEmailsForRecord(
        string $moduleName,
        int $recordId,
        ?PermissionContext $context = null
    ): array {
        if (
            $this->pdo === null
            || $context === null
            || !$context->isAuthenticated()
            || !$this->accessPolicy->canAccessTargetRecord($moduleName, $recordId, $context, 'read')
        ) {
            return [];
        }

        $table = $this->tablePrefix . 'mod_emails_records';
        $filterCol = $this->resolveFilterColumn($moduleName);
        $params = [':record_id' => $recordId];
        $scopeSql = $this->accessPolicy->appendEmailScope($table, $context, $params);

        $sql = 'SELECT id, subject, from_email, from_name, to_email, reply_to, body_html, body_text, '
            . 'received_at, direction, email_status, mailbox_id, has_attachments '
            . "FROM `{$table}` "
            . "WHERE `{$filterCol}` = :record_id AND `special_access` = 1{$scopeSql} "
            . 'ORDER BY `received_at` DESC, `id` DESC';
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            /** @var array<int, array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$row) {
                if (isset($row['body_html']) && is_string($row['body_html']) && $row['body_html'] !== '') {
                    $sanitized = HtmlSanitizerService::sanitizeEmail($row['body_html'], false);
                    $row['body_html'] = $sanitized['html'];
                    $row['has_blocked_images'] = $sanitized['hasBlockedImages'];
                }
            }
            unset($row);

            return $rows;
        } catch (Exception $e) {
            error_log('Failed to fetch linked emails: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Rescans existing unlinked emails and attaches matching messages to contact, company, or ticket.
     *
     * @return array{matched_count: int, linked_emails: array<int, array<string, mixed>>} Rescan outcome.
     */
    public function rescanAndLinkEmailsForRecord(
        string $moduleName,
        int $recordId,
        ?PermissionContext $context = null
    ): array {
        $matchedCount = $this->rescanService->rescanEmailsForRecord($moduleName, $recordId, $context);
        $linkedEmails = $this->fetchLinkedEmailsForRecord($moduleName, $recordId, $context);

        return [
            'matched_count' => $matchedCount,
            'linked_emails' => $linkedEmails,
        ];
    }

    /**
     * Unlinks an email message from a record after enforcing email BOLA and edit capability.
     */
    public function unlinkEmailFromRecord(
        string $moduleName,
        int $recordId,
        int $emailId,
        ?PermissionContext $context = null,
        ?PermissionGuard $guardOverride = null
    ): bool {
        if (
            $this->pdo === null
            || !$this->accessPolicy->canEditEmail($emailId, $context, $guardOverride)
            || !$this->accessPolicy->canAccessTargetRecord($moduleName, $recordId, $context, 'edit', $guardOverride)
        ) {
            return false;
        }

        $table = $this->tablePrefix . 'mod_emails_records';
        $filterCol = $this->resolveFilterColumn($moduleName);

        try {
            $sql = "UPDATE `{$table}` SET `{$filterCol}` = NULL "
                . "WHERE `id` = :email_id AND `{$filterCol}` = :record_id";
            $stmt = $this->pdo->prepare($sql);

            return $stmt->execute([
                ':email_id'  => $emailId,
                ':record_id' => $recordId,
            ]);
        } catch (Exception $e) {
            error_log('Failed to unlink email: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Links an email message to a record after enforcing email BOLA and edit capability.
     */
    public function linkEmailToRecord(
        string $moduleName,
        int $recordId,
        int $emailId,
        ?PermissionContext $context = null,
        ?PermissionGuard $guardOverride = null
    ): bool {
        if (
            $this->pdo === null
            || !$this->accessPolicy->canEditEmail($emailId, $context, $guardOverride)
            || !$this->accessPolicy->canAccessTargetRecord($moduleName, $recordId, $context, 'edit', $guardOverride)
        ) {
            return false;
        }

        $table = $this->tablePrefix . 'mod_emails_records';
        $targetCol = $this->resolveFilterColumn($moduleName);

        try {
            $sql = "UPDATE `{$table}` SET `{$targetCol}` = :record_id WHERE `id` = :email_id";
            $stmt = $this->pdo->prepare($sql);

            return $stmt->execute([
                ':record_id' => $recordId,
                ':email_id'  => $emailId,
            ]);
        } catch (Exception $e) {
            error_log('Failed to link email: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Fetches candidate email records available to link with a record, scoped to accessible mailboxes/owners.
     *
     * @return array<int, array<string, mixed>> List of available email candidate records.
     */
    public function fetchAvailableEmailsToLink(
        string|int $moduleOrId,
        ?string $query = null,
        int $limit = 20,
        ?PermissionContext $context = null
    ): array {
        if ($this->pdo === null) {
            return [];
        }

        $moduleName = is_string($moduleOrId) && !is_numeric($moduleOrId) ? $moduleOrId : 'tickets';
        $filterCol = $this->resolveFilterColumn($moduleName);
        $table = $this->tablePrefix . 'mod_emails_records';
        $params = [];
        $scopeSql = $this->accessPolicy->appendEmailScope($table, $context, $params);
        $safeLimit = max(1, min(200, $limit));

        $sql = 'SELECT id, subject, from_email, from_name, to_email, received_at, direction '
            . "FROM `{$table}` "
            . "WHERE (`{$filterCol}` IS NULL OR `{$filterCol}` = 0) AND `special_access` = 1{$scopeSql} ";

        if ($query !== null && trim($query) !== '') {
            $term = '%' . trim($query) . '%';
            $sql .= 'AND (`subject` LIKE :q_sub OR `from_email` LIKE :q_mail OR `from_name` LIKE :q_name) ';
            $params[':q_sub'] = $term;
            $params[':q_mail'] = $term;
            $params[':q_name'] = $term;
        }

        $sql .= 'ORDER BY `received_at` DESC, `id` DESC LIMIT ' . $safeLimit;

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            /** @var array<int, array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('Failed to fetch available emails to link: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Fetches email context (ticket_no, subject, linked contact email) for compose dialog.
     *
     * @return array<string, mixed>|null Context data or null.
     */
    public function fetchTicketEmailContext(string|int $moduleOrId, ?int $recordId = null): ?array
    {
        if ($this->pdo === null) {
            return null;
        }

        $module = is_string($moduleOrId) && !is_numeric($moduleOrId) ? $moduleOrId : 'tickets';
        $id = $recordId ?? (int) $moduleOrId;

        return match ($module) {
            'contacts'  => $this->fetchContactEmailContext($id),
            'companies' => $this->fetchCompanyEmailContext($id),
            default     => $this->fetchTicketSpecificEmailContext($id),
        };
    }

    /**
     * Fetches active user mailboxes for compose dialog sender selector, scoped to accessible mailboxes.
     *
     * @return array<int, array<string, mixed>> List of active mailboxes.
     */
    public function fetchActiveMailboxes(?PermissionContext $context = null): array
    {
        if ($this->pdo === null) {
            return [];
        }

        $table = $this->tablePrefix . 'mod_user_mailboxes_records';
        $params = [];
        $scopeSql = $this->accessPolicy->appendMailboxScope($table, $context, $params);
        $sql = 'SELECT `id`, `name`, `email`, `from_name`, `is_default` '
            . "FROM `{$table}` "
            . "WHERE `status` = 'active' AND `special_access` = 1{$scopeSql} "
            . 'ORDER BY `is_default` DESC, `sort_order` ASC, `id` ASC';

        try {
            if ($context === null) {
                $stmt = $this->pdo->query($sql);
                /** @var array<int, array<string, mixed>>|false $rows */
                $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : false;
            } else {
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute($params);
                /** @var array<int, array<string, mixed>> $rows */
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }

            return is_array($rows) ? $rows : [];
        } catch (Exception $e) {
            error_log('Failed to fetch active mailboxes: ' . $e->getMessage());
            return [];
        }
    }

    private function resolveFilterColumn(string $moduleName): string
    {
        return match ($moduleName) {
            'contacts'  => 'contact_id',
            'companies' => 'company_id',
            default     => 'ticket_id',
        };
    }

    /**
     * Fetches contact email context for compose dialog.
     */
    private function fetchContactEmailContext(int $id): ?array
    {
        if ($this->pdo === null) {
            return null;
        }

        try {
            $contactsTable = $this->tablePrefix . 'mod_contacts_records';
            $cSql = 'SELECT id, email AS contact_email, '
                . "CONCAT_WS(' ', first_name, last_name) AS contact_name "
                . "FROM `{$contactsTable}` WHERE id = :id LIMIT 1";
            $stmt = $this->pdo->prepare($cSql);
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return $row !== false ? array_merge($row, ['ticket_no' => '', 'subject' => '']) : null;
        } catch (Exception $e) {
            error_log('Failed to fetch contact email context: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Fetches company email context for compose dialog.
     */
    private function fetchCompanyEmailContext(int $id): ?array
    {
        if ($this->pdo === null) {
            return null;
        }

        try {
            $companiesTable = $this->tablePrefix . 'mod_companies_records';
            $coSql = 'SELECT id, email AS contact_email, name AS contact_name '
                . "FROM `{$companiesTable}` WHERE id = :id LIMIT 1";
            $stmt = $this->pdo->prepare($coSql);
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return $row !== false ? array_merge($row, ['ticket_no' => '', 'subject' => '']) : null;
        } catch (Exception $e) {
            error_log('Failed to fetch company email context: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Fetches ticket-specific email context with linked contact for compose dialog.
     */
    private function fetchTicketSpecificEmailContext(int $id): ?array
    {
        if ($this->pdo === null) {
            return null;
        }

        $ticketsTable = $this->tablePrefix . 'mod_tickets_records';
        if ($this->tablePrefix === 'h_') {
            $sql = "SELECT id, ticket_no, subject, owner, '' AS contact_email, '' AS contact_name "
                . "FROM `{$ticketsTable}` WHERE id = :ticket_id LIMIT 1";
        } else {
            $relTable = $this->tablePrefix . 'rel_tickets_contacts_records';
            $contactsTable = $this->tablePrefix . 'mod_contacts_records';
            $sql = 'SELECT t.id, t.ticket_no, t.subject, t.owner, '
                . "c.email AS contact_email, CONCAT_WS(' ', c.first_name, c.last_name) AS contact_name "
                . "FROM `{$ticketsTable}` t "
                . "LEFT JOIN `{$relTable}` r ON r.ticket_id = t.id "
                . "LEFT JOIN `{$contactsTable}` c ON c.id = r.contact_id "
                . 'WHERE t.id = :ticket_id '
                . 'ORDER BY r.contact_id ASC LIMIT 1';
        }

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':ticket_id' => $id]);
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return $row !== false ? $row : null;
        } catch (Exception $e) {
            error_log('Failed to fetch ticket specific email context: ' . $e->getMessage());
            return null;
        }
    }
}
