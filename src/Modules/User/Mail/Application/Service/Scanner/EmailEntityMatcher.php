<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service\Scanner;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * Enterprise Scanner Entity Matcher across tiers (p_, t_, c_).
 *
 * Matches incoming email metadata against CRM tickets, contacts, and companies
 * using configured ticket number prefixes and email address candidates.
 *
 * @package App\Modules\Mail\Application\Service\Scanner
 */
final readonly class EmailEntityMatcher
{
    private string $tablePrefix;

    /**
     * EmailEntityMatcher constructor.
     *
     * @param PDO         $pdo         Database connection handle.
     * @param string|null $tablePrefix Database table prefix (resolves dynamically if null).
     */
    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * Resolves CRM entity references (ticket, company, contact) from email subject, body, and addresses.
     *
     * @param string        $subject   Email subject line.
     * @param string        $bodyText  Email plaintext body content.
     * @param string        $fromEmail Sender email address.
     * @param array<string> $toEmails  List of recipient email addresses.
     * @return array{ticket_id: ?int, contact_id: ?int, company_id: ?int, module_prefix: ?string}
     */
    public function resolveEntities(
        string $subject,
        string $bodyText,
        string $fromEmail,
        array $toEmails
    ): array {
        $ticketId = $this->lookupTicketByPrefix($subject, $bodyText);
        $companyId = null;
        $contactId = null;
        $modulePrefix = null;

        if ($ticketId !== null) {
            $modulePrefix = 'TICK';
            $companyId = $this->lookupTicketCompanyId($ticketId);
            $contactId = $this->lookupTicketContactId($ticketId);
        }

        if ($contactId === null) {
            $contactInfo = $this->lookupContactByEmailAddresses([$fromEmail, ...$toEmails]);
            if ($contactInfo !== null) {
                $contactId = $contactInfo['id'];
                if ($companyId === null && $contactInfo['company_id'] !== null) {
                    $companyId = $contactInfo['company_id'];
                }
            }
        }

        if ($companyId === null) {
            $companyId = $this->lookupCompanyByEmailAddresses([$fromEmail, ...$toEmails]);
        }

        return [
            'ticket_id'     => $ticketId,
            'contact_id'    => $contactId,
            'company_id'    => $companyId,
            'module_prefix' => $modulePrefix,
        ];
    }

    /**
     * Looks up ticket ID using configured prefix pattern in subject or body text.
     *
     * @param string $subject  Email subject.
     * @param string $bodyText Plaintext body.
     * @return int|null Ticket ID or null if not found.
     */
    public function lookupTicketByPrefix(string $subject, string $bodyText): ?int
    {
        $prefix = $this->loadConfiguredTicketPrefix();
        $pattern = '/(?:\[#|\b)(' . preg_quote($prefix, '/') . '-\d{4}-\d+)(?:\]|\b)/i';

        if (!preg_match($pattern, $subject, $m) && !preg_match($pattern, $bodyText, $m)) {
            return null;
        }

        $ticketNo = strtoupper($m[1]);
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_tickets_records');
        $sql = "SELECT `id` FROM {$table} WHERE `ticket_no` = :no AND `special_access` = 1 LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':no' => $ticketNo]);
        $id = $stmt->fetchColumn();

        return $id !== false ? (int) $id : null;
    }

    /**
     * Retrieves configured ticket prefix from core_prefix_records.
     */
    public function loadConfiguredTicketPrefix(): string
    {
        $prefixTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_prefix_records');
        $moduleTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');
        $sql = "SELECT p.`prefix` FROM {$prefixTable} p "
            . "INNER JOIN {$moduleTable} m ON m.`id` = p.`module_id` "
            . "WHERE m.`name` = 'tickets' AND p.`special_access` = 1 LIMIT 1";
        $stmt = $this->pdo->query($sql);
        $val = $stmt !== false ? $stmt->fetchColumn() : false;

        return is_string($val) && $val !== '' ? $val : 'TICK';
    }

    /**
     * Looks up company_id linked to ticket.
     */
    public function lookupTicketCompanyId(int $ticketId): ?int
    {
        $table = $this->tablePrefix . 'mod_tickets_records';
        $sql = "SELECT `company_id` FROM {$table} WHERE `id` = :id LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $ticketId]);
        $val = $stmt->fetchColumn();

        return $val !== false && (int) $val > 0 ? (int) $val : null;
    }

    /**
     * Looks up contact_id associated with ticket via intermediate relation table.
     */
    public function lookupTicketContactId(int $ticketId): ?int
    {
        $table = $this->tablePrefix . 'rel_tickets_contacts_records';
        $sql = "SELECT `contact_id` FROM {$table} WHERE `ticket_id` = :id LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $ticketId]);
        $val = $stmt->fetchColumn();

        return $val !== false && (int) $val > 0 ? (int) $val : null;
    }

    /**
     * Matches contact record by checking candidate email addresses.
     *
     * @param array<string> $addresses Candidate emails.
     * @return array{id: int, company_id: ?int}|null Contact ID and linked company ID.
     */
    public function lookupContactByEmailAddresses(array $addresses): ?array
    {
        $table = $this->tablePrefix . 'mod_contacts_records';
        $sql = "SELECT `id`, `parent_id` FROM {$table} "
            . "WHERE (`email` = :em1 OR `secondary_email` = :em2) "
            . "LIMIT 1";
        $stmt = $this->pdo->prepare($sql);

        foreach ($addresses as $rawEmail) {
            $email = $this->cleanEmail($rawEmail);
            if ($email === '') {
                continue;
            }
            $stmt->execute([':em1' => $email, ':em2' => $email]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $contactId = (int) $row['id'];
                $companyId = !empty($row['parent_id']) ? (int) $row['parent_id'] : null;

                if ($companyId === null) {
                    $companyId = $this->lookupCompanyForContact($contactId);
                }

                return ['id' => $contactId, 'company_id' => $companyId];
            }
        }

        return null;
    }

    /**
     * Finds linked company via M:N relation table if contact parent_id was null.
     */
    public function lookupCompanyForContact(int $contactId): ?int
    {
        $table = $this->tablePrefix . 'rel_companies_contacts_records';
        $sql = "SELECT `company_id` FROM {$table} WHERE `contact_id` = :cid LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':cid' => $contactId]);
        $val = $stmt->fetchColumn();

        return $val !== false && (int) $val > 0 ? (int) $val : null;
    }

    /**
     * Matches company record by checking candidate email addresses.
     *
     * @param array<string> $addresses Candidate emails.
     * @return int|null Company ID or null if not found.
     */
    public function lookupCompanyByEmailAddresses(array $addresses): ?int
    {
        $table = $this->tablePrefix . 'mod_companies_records';
        $sql = "SELECT `id` FROM {$table} "
            . "WHERE (`email` = :em1 OR `secondary_email` = :em2) "
            . "LIMIT 1";
        $stmt = $this->pdo->prepare($sql);

        foreach ($addresses as $rawEmail) {
            $email = $this->cleanEmail($rawEmail);
            if ($email === '') {
                continue;
            }
            $stmt->execute([':em1' => $email, ':em2' => $email]);
            $val = $stmt->fetchColumn();
            if ($val !== false && (int) $val > 0) {
                return (int) $val;
            }
        }

        return null;
    }

    /**
     * Normalizes email address.
     */
    private function cleanEmail(string $value): string
    {
        if (preg_match('/<([^>]+)>/', $value, $m)) {
            $value = $m[1];
        }

        return strtolower(trim($value));
    }
}
