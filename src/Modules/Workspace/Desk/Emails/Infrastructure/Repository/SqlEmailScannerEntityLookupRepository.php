<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\EmailScannerEntityLookupRepositoryInterface;
use PDO;

/**
 * SQL implementation matching inbound email metadata against tickets, contacts, companies, and sender policies.
 */
final readonly class SqlEmailScannerEntityLookupRepository implements EmailScannerEntityLookupRepositoryInterface
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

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

    public function findTicketIdByNumber(string $ticketNo): ?int
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_tickets_records');
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM {$table} WHERE `ticket_no` = :no AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':no' => $ticketNo]);
        $id = $stmt->fetchColumn();

        return $id !== false ? (int) $id : null;
    }

    public function findTicketCompanyId(int $ticketId): ?int
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_tickets_records');
        $stmt = $this->pdo->prepare("SELECT `company_id` FROM {$table} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $ticketId]);
        $val = $stmt->fetchColumn();

        return $val !== false && (int) $val > 0 ? (int) $val : null;
    }

    public function findTicketContactId(int $ticketId): ?int
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'rel_tickets_contacts_records');
        $stmt = $this->pdo->prepare("SELECT `contact_id` FROM {$table} WHERE `ticket_id` = :id LIMIT 1");
        $stmt->execute([':id' => $ticketId]);
        $val = $stmt->fetchColumn();

        return $val !== false && (int) $val > 0 ? (int) $val : null;
    }

    public function findContactWithCompanyByEmails(array $cleanEmails): ?array
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_contacts_records');
        $sql = "SELECT `id`, `parent_id` FROM {$table} "
            . 'WHERE (`email` = :em1 OR `secondary_email` = :em2) AND `special_access` = 1 LIMIT 1';
        $stmt = $this->pdo->prepare($sql);

        foreach ($cleanEmails as $email) {
            if ($email === '') {
                continue;
            }
            $stmt->execute([':em1' => $email, ':em2' => $email]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $contactId = (int) $row['id'];
                $companyId = !empty($row['parent_id'])
                    ? (int) $row['parent_id']
                    : $this->findCompanyIdForContact($contactId);

                return ['id' => $contactId, 'company_id' => $companyId];
            }
        }

        return null;
    }

    public function findCompanyIdForContact(int $contactId): ?int
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'rel_companies_contacts_records');
        $stmt = $this->pdo->prepare("SELECT `company_id` FROM {$table} WHERE `contact_id` = :cid LIMIT 1");
        $stmt->execute([':cid' => $contactId]);
        $val = $stmt->fetchColumn();

        return $val !== false && (int) $val > 0 ? (int) $val : null;
    }

    public function findCompanyIdByEmails(array $cleanEmails): ?int
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_companies_records');
        $sql = "SELECT `id` FROM {$table} "
            . 'WHERE (`email` = :em1 OR `secondary_email` = :em2) AND `special_access` = 1 LIMIT 1';
        $stmt = $this->pdo->prepare($sql);

        foreach ($cleanEmails as $email) {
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

    public function isSenderAuthorizedForTicket(int $ticketId, string $cleanEmail): bool
    {
        if ($ticketId <= 0 || $cleanEmail === '') {
            return false;
        }
        if (
            $this->isActiveInternalUserEmail($cleanEmail)
            || $this->isTicketRequesterOrContactEmail($ticketId, $cleanEmail)
        ) {
            return true;
        }

        return $this->isTicketCompanyEmail($ticketId, $cleanEmail);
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
        $cmpId = $this->findTicketCompanyId($ticketId);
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
}
