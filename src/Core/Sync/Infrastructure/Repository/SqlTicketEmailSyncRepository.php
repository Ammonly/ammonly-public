<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Domain\Repository\TicketEmailSyncRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * SQL implementation of ticket-linked email synchronization persistence between CRM and Helpdesk.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlTicketEmailSyncRepository implements TicketEmailSyncRepositoryInterface
{
    public function __construct(
        private PDO $pdo
    ) {
    }

    /** {@inheritdoc} */
    public function findCrmEmailById(int $crmEmailId): ?array
    {
        $crmPrefix = AppTier::crm()->prefix();
        $crmEmailsTable = AppTier::crm()->moduleTable('emails');
        try {
            $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $crmEmailsTable));
            if ($cols === []) {
                return null;
            }
            $colSql = implode(', ', array_map(SqlIdentifierValidator::quote(...), $cols));
            $stmt = $this->pdo->prepare("SELECT {$colSql} FROM `{$crmPrefix}mod_emails_records` WHERE `id` = :id "
                . "LIMIT 1");
            $stmt->execute([':id' => $crmEmailId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (Exception $e) {
            error_log($e->getMessage());
            return null;
        }
    }

    /** {@inheritdoc} */
    public function findSyncEnabledCrmEmailIdsByTicket(int $crmTicketId): array
    {
        $crmPrefix = AppTier::crm()->prefix();
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `id` FROM `{$crmPrefix}mod_emails_records` "
                . 'WHERE `ticket_id` = :tid AND `is_sync_enabled` = 1 AND `special_access` = 1'
            );
            $stmt->execute([':tid' => $crmTicketId]);

            return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        } catch (Exception $e) {
            error_log($e->getMessage());
            return [];
        }
    }

    /** {@inheritdoc} */
    public function findHelpdeskTicketIdFromIdentityMap(int $crmTicketId): ?int
    {
        return $this->resolveHelpdeskMappedId('tickets', $crmTicketId);
    }

    /** {@inheritdoc} */
    public function upsertHelpdeskEmailFromCrm(int $crmEmailId, int $hdTicketId, array $crmEmail): int
    {
        $helpdeskPrefix = AppTier::helpdesk()->prefix();
        $existingStmt = $this->pdo->prepare(
            "SELECT `id` FROM `{$helpdeskPrefix}mod_emails_records` WHERE `crm_email_id` = :eid LIMIT 1"
        );
        $existingStmt->execute([':eid' => $crmEmailId]);
        $existingId = $existingStmt->fetchColumn();

        [$hdCompanyId, $hdContactId] = $this->resolveHelpdeskTenantForeignKeys($hdTicketId, $crmEmail);

        $payload = [
            ':crm_id'  => $crmEmailId,
            ':tid'     => $hdTicketId,
            ':cid'     => $hdCompanyId,
            ':cnt_id'  => $hdContactId,
            ':dir'     => (string) ($crmEmail['direction'] ?? 'inbound'),
            ':fname'   => (string) ($crmEmail['from_name'] ?? ''),
            ':femail'  => (string) ($crmEmail['from_email'] ?? ''),
            ':to_em'   => (string) ($crmEmail['to_email'] ?? ($crmEmail['to_emails'] ?? '')),
            ':subj'    => (string) ($crmEmail['subject'] ?? ''),
            ':bhtml'   => (string) ($crmEmail['body_html'] ?? ''),
            ':btext'   => (string) ($crmEmail['body_text'] ?? ''),
            ':sent_at' => (string) ($crmEmail['received_at'] ?? date('Y-m-d H:i:s')),
        ];

        if ($existingId !== false && (int) $existingId > 0) {
            $targetId = (int) $existingId;
            $updPayload = $payload;
            unset($updPayload[':crm_id']);
            $updPayload[':id'] = $targetId;
            $upd = $this->pdo->prepare(
                "UPDATE `{$helpdeskPrefix}mod_emails_records` SET `ticket_id` = :tid, `company_id` = :cid, "
                . '`contact_id` = :cnt_id, `direction` = :dir, `from_name` = :fname, `from_email` = :femail, '
                . '`to_emails` = :to_em, `subject` = :subj, `body_html` = :bhtml, `body_text` = :btext, '
                . '`sent_at` = :sent_at WHERE `id` = :id'
            );
            $upd->execute($updPayload);

            return $targetId;
        }

        $ins = $this->pdo->prepare(
            "INSERT INTO `{$helpdeskPrefix}mod_emails_records` (`crm_email_id`, `ticket_id`, `company_id`, "
                . "`contact_id`, "
            . '`direction`, `from_name`, `from_email`, `to_emails`, `subject`, `body_html`, `body_text`, '
            . '`sent_at`, `is_sync_enabled`, `special_access`, `created_by`, `owner`) '
            . 'VALUES (:crm_id, :tid, :cid, :cnt_id, :dir, :fname, :femail, :to_em, :subj, :bhtml, :btext, '
            . ':sent_at, 1, 1, 1, 1)'
        );
        $ins->execute($payload);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Resolves Helpdesk-scoped company_id and contact_id without ever copying raw CRM surrogate IDs.
     *
     * @param array<string, mixed> $crmEmail
     * @return array{0: ?int, 1: ?int}
     */
    private function resolveHelpdeskTenantForeignKeys(int $hdTicketId, array $crmEmail): array
    {
        $ticketMeta = $this->findHelpdeskTicketMetadata($hdTicketId);
        $crmCompanyId = isset($crmEmail['company_id']) && is_numeric($crmEmail['company_id'])
            ? (int) $crmEmail['company_id']
            : 0;
        $crmContactId = isset($crmEmail['contact_id']) && is_numeric($crmEmail['contact_id'])
            ? (int) $crmEmail['contact_id']
            : 0;

        $mappedCompanyId = $crmCompanyId > 0 ? $this->resolveHelpdeskMappedId('companies', $crmCompanyId) : null;
        $mappedContactId = $crmContactId > 0 ? $this->resolveHelpdeskMappedId('contacts', $crmContactId) : null;

        $hdCompanyId = $ticketMeta['company_id'] ?? $mappedCompanyId;
        $hdContactId = $mappedContactId ?? $ticketMeta['contact_id'];

        return [$hdCompanyId, $hdContactId];
    }

    /**
     * @return array{company_id: ?int, contact_id: ?int}
     */
    private function findHelpdeskTicketMetadata(int $hdTicketId): array
    {
        $helpdeskPrefix = AppTier::helpdesk()->prefix();
        $helpdeskTicketsTable = AppTier::helpdesk()->moduleTable('tickets');
        $result = ['company_id' => null, 'contact_id' => null];
        $cols = $hdTicketId > 0 ? SqlTableSchemaHelper::getTableColumns($this->pdo, $helpdeskTicketsTable) : [];
        $select = array_values(array_filter(
            ['company_id', 'contact_id'],
            static fn(string $c): bool => isset($cols[$c])
        ));
        if ($select === []) {
            return $result;
        }

        try {
            $quoted = implode(', ', array_map(SqlIdentifierValidator::quote(...), $select));
            $stmt = $this->pdo->prepare("SELECT {$quoted} FROM `{$helpdeskPrefix}mod_tickets_records` "
                . "WHERE `id` = :tid LIMIT 1");
            $stmt->execute([':tid' => $hdTicketId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $result['company_id'] = isset($row['company_id']) && (int) $row['company_id'] > 0
                    ? (int) $row['company_id']
                    : null;
                $result['contact_id'] = isset($row['contact_id']) && (int) $row['contact_id'] > 0
                    ? (int) $row['contact_id']
                    : null;
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return $result;
    }

    private function resolveHelpdeskMappedId(string $module, int $crmRecordId): ?int
    {
        if ($crmRecordId <= 0) {
            return null;
        }
        $table = SyncTierTableResolver::resolveAccessibleTable($this->pdo, 'core_sync_identity_map', 'helpdesk');
        if ($table === null) {
            return null;
        }
        $safeTable = SqlIdentifierValidator::quote($table);

        return $this->queryIdentityMapScalar(
            "SELECT `target_record_id` FROM {$safeTable} "
            . 'WHERE `source_tier` = :st AND `source_module` = :sm AND `source_record_id` = :id '
            . 'AND `target_tier` = :tt AND `target_module` = :tm LIMIT 1',
            [':st' => 'crm', ':sm' => $module, ':id' => $crmRecordId, ':tt' => 'helpdesk', ':tm' => $module]
        ) ?? $this->queryIdentityMapScalar(
            "SELECT `source_record_id` FROM {$safeTable} "
            . 'WHERE `source_tier` = :st AND `source_module` = :sm AND `target_tier` = :tt '
            . 'AND `target_module` = :tm AND `target_record_id` = :id LIMIT 1',
            [':st' => 'helpdesk', ':sm' => $module, ':tt' => 'crm', ':tm' => $module, ':id' => $crmRecordId]
        );
    }

    /** @param array<string, mixed> $params */
    private function queryIdentityMapScalar(string $sql, array $params): ?int
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $val = $stmt->fetchColumn();

            return ($val !== false && (int) $val > 0) ? (int) $val : null;
        } catch (Exception $e) {
            error_log($e->getMessage());

            return null;
        }
    }
}
