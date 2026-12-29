<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlNumberingPrefixRepository;
use App\Core\Engine\Infrastructure\Repository\SqlConversionMappingRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Workflows\Domain\Repository\WorkflowTicketActionRepositoryInterface;
use PDO;

/**
 * SQL repository for workflow ticket actions, contact lookup, and dynamic `#34` prefix sequences.
 */
final readonly class SqlWorkflowTicketActionRepository implements WorkflowTicketActionRepositoryInterface
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolved);
    }

    /** {@inheritdoc} */
    public function findContactByEmail(string $email): ?array
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_contacts_records');
        $sql = "SELECT `id`, `first_name`, `last_name`, `company_id` "
            . "FROM {$table} WHERE `email` = :email AND `special_access` = 1 LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':email' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** {@inheritdoc} */
    public function findLinkedCompanyIdForContact(int $contactId): ?int
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'rel_companies_contacts_records');
        $sql = "SELECT `company_id` FROM {$table} WHERE `contact_id` = :cid LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':cid' => $contactId]);
        $val = $stmt->fetchColumn();

        return $val !== false && is_numeric($val) ? (int) $val : null;
    }

    /** {@inheritdoc} */
    public function linkContactAndCompanyToEmail(int $emailId, int $contactId, ?int $companyId): void
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_emails_records');
        $sql = "UPDATE {$table} SET `contact_id` = :cid, `company_id` = :co WHERE `id` = :id AND `special_access` = 1";
        $this->pdo->prepare($sql)->execute([':cid' => $contactId, ':co' => $companyId, ':id' => $emailId]);
    }

    /** {@inheritdoc} */
    public function createTicketRecord(string $ticketNo, string $subject, ?int $companyId, string $description): int
    {
        $spec = SqlConversionMappingRepository::findTransition('emails', 'tickets', $this->pdo, $this->tablePrefix);
        $defaults = is_array($spec['defaultTargetValues'] ?? null) ? $spec['defaultTargetValues'] : [];
        $ownerId = max(1, SqlNumberingPrefixRepository::resolveFallbackOwnerId($this->pdo, $this->tablePrefix));
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_tickets_records');

        $insertSql = "INSERT INTO {$table} ("
            . '`ticket_no`, `subject`, `company_id`, `ticket_type`, `ticket_status`, `category`, '
            . '`priority`, `channel`, `description`, `owner`, `created_by`'
            . ') VALUES (:ticket_no, :subject, :company_id, :ticket_type, :ticket_status, :category, '
            . ':priority, :channel, :description, :owner, :created_by)';
        $stmt = $this->pdo->prepare($insertSql);
        $stmt->execute([
            ':ticket_no'     => $ticketNo,
            ':subject'       => $subject,
            ':company_id'    => $companyId,
            ':ticket_type'   => (string) ($defaults['ticket_type'] ?? 'incident'),
            ':ticket_status' => (string) ($defaults['ticket_status'] ?? 'verification'),
            ':category'      => (string) ($defaults['category'] ?? 'software'),
            ':priority'      => (string) ($defaults['priority'] ?? 'p3_medium'),
            ':channel'       => (string) ($defaults['channel'] ?? 'email'),
            ':description'   => $description,
            ':owner'         => $ownerId,
            ':created_by'    => $ownerId,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** {@inheritdoc} */
    public function linkRequesterContactToTicket(int $ticketId, int $contactId): void
    {
        $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $insertVerb = $isSqlite ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
        $relSql = "{$insertVerb} `{$this->tablePrefix}rel_tickets_contacts_records` "
            . "(`ticket_id`, `contact_id`, `role`) VALUES (:tid, :cid, 'requester')";
        $this->pdo->prepare($relSql)->execute([':tid' => $ticketId, ':cid' => $contactId]);
    }

    /** {@inheritdoc} */
    public function linkTicketToEmail(int $emailId, int $ticketId): void
    {
        $sql = "UPDATE `{$this->tablePrefix}mod_emails_records` SET `ticket_id` = :tid WHERE `id` = :id";
        $this->pdo->prepare($sql)->execute([':tid' => $ticketId, ':id' => $emailId]);
    }

    /** {@inheritdoc} */
    public function claimNextModulePrefixSequence(string $moduleName): ?array
    {
        return SqlNumberingPrefixRepository::claimNextSequenceForModule($moduleName, $this->pdo, $this->tablePrefix);
    }
}
