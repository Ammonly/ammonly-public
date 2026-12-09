<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service\Scanner;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * Matches incoming email metadata against CRM tickets, contacts, and companies.
 */
final readonly class EmailEntityMatcher
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * @param array<string> $toEmails
     * @return array{ticket_id: ?int, contact_id: ?int, company_id: ?int, module_prefix: ?string}
     */
    public function resolveEntities(string $subject, string $bodyText, string $fromEmail, array $toEmails): array
    {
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
            $contactInfo = $this->lookupContactByEmailAddresses([$fromEmail]);
            if ($contactInfo !== null) {
                $contactId = $contactInfo['id'];
                if ($companyId === null && $contactInfo['company_id'] !== null) {
                    $companyId = $contactInfo['company_id'];
                }
            }
        }

        if ($companyId === null) {
            $companyId = $this->lookupCompanyByEmailAddresses([$fromEmail]);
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
            . 'WHERE (`email` = :em1 OR `secondary_email` = :em2) AND `special_access` = 1 '
            . 'LIMIT 1';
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
            . 'WHERE (`email` = :em1 OR `secondary_email` = :em2) AND `special_access` = 1 '
            . 'LIMIT 1';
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
     * Evaluates configurable inbound ticket linking trust policy (`#166`) for a candidate `TICK-*` match.
     *
     * @return array{allowed: bool, sender_matches_party: bool, auth_ok: bool, policy: string}
     */
    public function evaluateInboundTicketBinding(
        int $ticketId,
        string $fromEmail,
        string $spfStatus = 'none',
        string $dkimStatus = 'none',
        string $dmarcStatus = 'none',
        ?string $policyOverride = null,
    ): array {
        $rawPolicy = $policyOverride !== null && trim($policyOverride) !== ''
            ? $policyOverride
            : RuntimeSettingResolver::getString(
                'mail.inbound_ticket_link_policy',
                $this->pdo,
                $this->tablePrefix,
                'verified_party_or_internal'
            );
        $policy = strtolower(trim($rawPolicy));
        $authFailed = in_array(strtolower(trim($spfStatus)), ['fail', 'softfail'], true)
            || strtolower(trim($dkimStatus)) === 'fail'
            || strtolower(trim($dmarcStatus)) === 'fail';
        $authOk = !$authFailed;
        $cleanFrom = $this->cleanEmail($fromEmail);
        $matchesParty = $ticketId > 0 && $cleanFrom !== '' && $this->isSenderAuthorizedForTicket($ticketId, $cleanFrom);

        $allowed = match ($policy) {
            'disabled', 'off', 'workflow_only' => false,
            'allow_all'                        => true,
            'any_non_failing_sender'           => $authOk,
            default                            => $authOk && $matchesParty,
        };

        return [
            'allowed'              => $allowed,
            'sender_matches_party' => $matchesParty,
            'auth_ok'              => $authOk,
            'policy'               => $policy,
        ];
    }

    public function isSenderAuthorizedForTicket(int $ticketId, string $rawEmail): bool
    {
        $email = $this->cleanEmail($rawEmail);
        if ($ticketId <= 0 || $email === '') {
            return false;
        }
        if ($this->isActiveInternalUserEmail($email) || $this->isTicketRequesterOrContactEmail($ticketId, $email)) {
            return true;
        }

        return $this->isTicketCompanyEmail($ticketId, $email);
    }

    private function isActiveInternalUserEmail(string $email): bool
    {
        $uTbl = $this->tablePrefix . 'mod_users_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $uTbl) === []) {
            return false;
        }
        $quoted = SqlIdentifierValidator::quote($uTbl);
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM {$quoted} WHERE LOWER(`email`) = :em AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':em' => $email]);

        return $stmt->fetchColumn() !== false;
    }

    private function isTicketRequesterOrContactEmail(int $ticketId, string $email): bool
    {
        $tTbl = $this->tablePrefix . 'mod_tickets_records';
        $tCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tTbl);
        if (isset($tCols['requester_email'])) {
            $qt = SqlIdentifierValidator::quote($tTbl);
            $stmt = $this->pdo->prepare(
                "SELECT 1 FROM {$qt} WHERE `id` = :id AND LOWER(`requester_email`) = :em AND `special_access` = 1"
            );
            $stmt->execute([':id' => $ticketId, ':em' => $email]);
            if ($stmt->fetchColumn() !== false) {
                return true;
            }
        }
        $relTbl = $this->tablePrefix . 'rel_tickets_contacts_records';
        $cntTbl = $this->tablePrefix . 'mod_contacts_records';
        if (
            SqlTableSchemaHelper::getTableColumns($this->pdo, $relTbl) === []
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $cntTbl) === []
        ) {
            return false;
        }
        $qr = SqlIdentifierValidator::quote($relTbl);
        $qc = SqlIdentifierValidator::quote($cntTbl);
        $cStmt = $this->pdo->prepare(
            "SELECT 1 FROM {$qr} r INNER JOIN {$qc} c ON c.`id` = r.`contact_id` "
            . 'WHERE r.`ticket_id` = :tid AND c.`special_access` = 1 '
            . 'AND (LOWER(c.`email`) = :em1 OR LOWER(c.`secondary_email`) = :em2) LIMIT 1'
        );
        $cStmt->execute([':tid' => $ticketId, ':em1' => $email, ':em2' => $email]);

        return $cStmt->fetchColumn() !== false;
    }

    private function isTicketCompanyEmail(int $ticketId, string $email): bool
    {
        $cmpId = $this->lookupTicketCompanyId($ticketId);
        $cmpTbl = $this->tablePrefix . 'mod_companies_records';
        if ($cmpId === null || SqlTableSchemaHelper::getTableColumns($this->pdo, $cmpTbl) === []) {
            return false;
        }
        $qcmp = SqlIdentifierValidator::quote($cmpTbl);
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM {$qcmp} WHERE `id` = :id AND `special_access` = 1 "
            . 'AND (LOWER(`email`) = :em1 OR LOWER(`secondary_email`) = :em2) LIMIT 1'
        );
        $stmt->execute([':id' => $cmpId, ':em1' => $email, ':em2' => $email]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Resolves authorized workflow target ticket ID according to node parameters and system settings (`#166`).
     *
     * @param array<string, mixed> $currentData
     * @param array<string, mixed> $params
     */
    public function resolveAuthorizedWorkflowTicketId(
        int $currentTicketId,
        int $candidateTicketId,
        array $currentData,
        array $params,
    ): int {
        $ticketId = $currentTicketId > 0 ? $currentTicketId : $candidateTicketId;
        if ($ticketId <= 0) {
            return 0;
        }
        $fromEmail = trim((string) ($currentData['from_email'] ?? ''));
        $mode = strtolower(trim((string) ($params['sender_match_mode'] ?? 'inherit_settings')));
        if ($fromEmail === '' && $mode === 'inherit_settings') {
            return $ticketId;
        }
        $requireAuth = !array_key_exists('require_sender_auth', $params) || !empty($params['require_sender_auth']);
        $policyOverride = match ($mode) {
            'verified_party_or_internal', 'ticket_party_or_internal' => 'verified_party_or_internal',
            'any_non_failing_sender', 'any_non_failing'              => 'any_non_failing_sender',
            'allow_all' => $requireAuth ? 'any_non_failing_sender' : 'allow_all',
            default     => null,
        };
        $spf = $requireAuth ? (string) ($currentData['spf_status'] ?? 'none') : 'pass';
        $dkim = $requireAuth ? (string) ($currentData['dkim_status'] ?? 'none') : 'pass';
        $dmarc = $requireAuth ? (string) ($currentData['dmarc_status'] ?? 'none') : 'pass';
        $verdict = $this->evaluateInboundTicketBinding($ticketId, $fromEmail, $spf, $dkim, $dmarc, $policyOverride);
        $allowed = ($mode === 'inherit_settings' && $verdict['policy'] === 'workflow_only')
            ? ($verdict['auth_ok'] && $verdict['sender_matches_party'])
            : $verdict['allowed'];

        return $allowed ? $ticketId : 0;
    }

    private function cleanEmail(string $value): string
    {
        if (preg_match('/<([^>]+)>/', $value, $m)) {
            $value = $m[1];
        }

        return strtolower(trim($value));
    }
}
