<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service\Association;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Mail\Domain\Model\MailMessageDetailDto;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * SQL persistence helper for mod_emails_records CRM context associations across tiers (p_, h_, c_, s_).
 *
 * @package App\Modules\Mail\Application\Service\Association
 */
final readonly class SqlEmailAssociationRepository
{
    private const array ALLOWED_RELATION_COLUMNS = [
        'company_id',
        'partner_id',
        'contact_id',
        'project_id',
        'contract_id',
        'ticket_id',
        'task_id',
    ];

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * Finds primary key of existing record in mod_emails_records scoped by mailbox_id and owner.
     */
    public function findExistingEmailId(
        int $mailboxId,
        ?string $msgId,
        string $fromEmail,
        string $subject,
        ?int $ownerId = null
    ): ?int {
        $table = $this->tablePrefix . 'mod_emails_records';
        $ownerSql = ($ownerId !== null && $ownerId > 0) ? ' AND `owner` = :own' : '';

        if (!empty($msgId)) {
            $params = [':mid' => $msgId, ':mbx' => $mailboxId];
            if ($ownerId !== null && $ownerId > 0) {
                $params[':own'] = $ownerId;
            }
            $stmt = $this->pdo->prepare(
                "SELECT `id` FROM `{$table}` WHERE `message_id` = :mid AND `mailbox_id` = :mbx{$ownerSql} "
                . "AND `special_access` = 1 LIMIT 1"
            );
            $stmt->execute($params);
            $id = $stmt->fetchColumn();
            if ($id !== false) {
                return (int) $id;
            }
        }

        $normalizedSubject = mb_substr($subject !== '' ? $subject : '(No Subject)', 0, 255);
        $fallbackParams = [':mbx' => $mailboxId, ':frm' => $fromEmail, ':sub' => $normalizedSubject];
        if ($ownerId !== null && $ownerId > 0) {
            $fallbackParams[':own'] = $ownerId;
        }
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM `{$table}` WHERE `mailbox_id` = :mbx AND `from_email` = :frm "
            . "AND `subject` = :sub{$ownerSql} AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute($fallbackParams);
        $id = $stmt->fetchColumn();

        return $id !== false ? (int) $id : null;
    }

    /**
     * Loads raw persisted association record columns from mod_emails_records.
     *
     * @return array<string, mixed>|null
     */
    public function loadAssociationRow(
        int $emailRecordId,
        ?int $mailboxId = null,
        ?int $ownerId = null
    ): ?array {
        $table = $this->tablePrefix . 'mod_emails_records';
        $params = [':id' => $emailRecordId];
        $scopeSql = $this->buildRecordScopeClause($mailboxId, $ownerId, $params);
        $sql = "SELECT `company_id`, `contact_id`, `partner_id`, `ticket_id`, "
            . "`project_id`, `contract_id`, `task_id` "
            . "FROM `{$table}` WHERE `id` = :id{$scopeSql} LIMIT 1";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (Exception $e) {
            error_log('[SqlEmailAssociationRepository] Failed to load association row: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Updates a single whitelisted relation column on an existing email record.
     */
    public function updateRelationColumn(
        int $emailRecordId,
        string $column,
        int $recordId,
        ?int $mailboxId = null,
        ?int $ownerId = null
    ): void {
        if (!in_array($column, self::ALLOWED_RELATION_COLUMNS, true)) {
            throw new InvalidArgumentException('Unsupported email association column.');
        }

        $table = $this->tablePrefix . 'mod_emails_records';
        $params = [':rid' => $recordId, ':id' => $emailRecordId];
        $scopeSql = $this->buildRecordScopeClause($mailboxId, $ownerId, $params);
        $stmt = $this->pdo->prepare("UPDATE `{$table}` SET `{$column}` = :rid WHERE `id` = :id{$scopeSql}");
        $stmt->execute($params);
    }

    /**
     * Executes database unlink statement for specified relation type.
     */
    public function executeUnlink(
        int $emailId,
        string $relationType,
        ?int $mailboxId = null,
        ?int $ownerId = null
    ): void {
        $table = $this->tablePrefix . 'mod_emails_records';
        $params = [':id' => $emailId];
        $scopeSql = $this->buildRecordScopeClause($mailboxId, $ownerId, $params);
        $sql = match ($relationType) {
            'company'    => "UPDATE `{$table}` SET `company_id` = NULL WHERE `id` = :id{$scopeSql}",
            'partner'    => "UPDATE `{$table}` SET `partner_id` = NULL WHERE `id` = :id{$scopeSql}",
            'contact'    => "UPDATE `{$table}` SET `contact_id` = NULL WHERE `id` = :id{$scopeSql}",
            'party'      => "UPDATE `{$table}` SET `company_id` = NULL, `partner_id` = NULL, `contact_id` = NULL "
                . "WHERE `id` = :id{$scopeSql}",
            'process'    => "UPDATE `{$table}` SET `project_id` = NULL, `contract_id` = NULL "
                . "WHERE `id` = :id{$scopeSql}",
            'subprocess' => "UPDATE `{$table}` SET `ticket_id` = NULL, `task_id` = NULL WHERE `id` = :id{$scopeSql}",
            default      => "UPDATE `{$table}` SET `company_id` = NULL, `partner_id` = NULL, `contact_id` = NULL, "
                . "`ticket_id` = NULL, `project_id` = NULL, `contract_id` = NULL, `task_id` = NULL "
                . "WHERE `id` = :id{$scopeSql}",
        };

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    /**
     * Persists or updates associations in mod_emails_records.
     *
     * @param int|null $existingId Existing record ID.
     * @param int $mailboxId Mailbox ID.
     * @param MailMessageDetailDto $detail Message detail DTO.
     * @param array<string, mixed> $crmContext CRM relations context map.
     * @param int $userId Current user ID.
     * @return int Persisted record ID.
     */
    public function persistAssociations(
        ?int $existingId,
        int $mailboxId,
        MailMessageDetailDto $detail,
        array $crmContext,
        int $userId
    ): int {
        $table = $this->tablePrefix . 'mod_emails_records';
        $relParams = $this->extractRelationParams($crmContext);
        $actorId = $userId > 0 ? $userId : 1;

        if ($existingId !== null && $existingId > 0) {
            $stmt = $this->pdo->prepare(
                "UPDATE `{$table}` SET `company_id` = :cid, `partner_id` = :ptid, `contact_id` = :ctid, "
                . "`ticket_id` = :tck, `task_id` = :tsk, `project_id` = :pid, `contract_id` = :crid "
                . "WHERE `id` = :id AND `mailbox_id` = :mbx AND `owner` = :own"
            );
            $stmt->execute($relParams + [':id' => $existingId, ':mbx' => $mailboxId, ':own' => $actorId]);

            return $existingId;
        }

        $summary = $detail->summary;
        $to = !empty($summary->to) ? (string) $summary->to[0] : '';
        $subject = mb_substr($summary->subject !== '' ? $summary->subject : '(No Subject)', 0, 255);
        $fromEmail = mb_substr(strtolower(trim(trim($summary->fromEmail), '<>')), 0, 128);
        $fromName = $summary->fromName !== '' ? mb_substr($summary->fromName, 0, 128) : null;
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$table}` (`subject`, `from_email`, `from_name`, `to_email`, `body_html`, `body_text`, "
            . "`message_id`, `mailbox_id`, `company_id`, `partner_id`, `contact_id`, `ticket_id`, `task_id`, "
            . "`project_id`, `contract_id`, `email_status`, `direction`, `received_at`, "
            . "`owner`, `created_by`, `special_access`) "
            . "VALUES (:sub, :frm, :fnm, :to, :bhtml, :btxt, :mid, :mbx, :cid, :ptid, :ctid, :tck, :tsk, "
            . ":pid, :crid, 'received', 'inbound', NOW(), :own, :crb, 1)"
        );
        $stmt->execute($relParams + [
            ':sub'   => $subject,
            ':frm'   => $fromEmail,
            ':fnm'   => $fromName,
            ':to'    => mb_substr($to, 0, 255),
            ':bhtml' => $detail->htmlBody !== '' ? $detail->htmlBody : null,
            ':btxt'  => $detail->textBody !== '' ? $detail->textBody : null,
            ':mid'   => $summary->messageId !== null ? mb_substr($summary->messageId, 0, 255) : null,
            ':mbx'   => $mailboxId,
            ':own'   => $actorId,
            ':crb'   => $actorId,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $crmContext
     * @return array<string, mixed>
     */
    private function extractRelationParams(array $crmContext): array
    {
        $subprocess = is_array($crmContext['subprocess'] ?? null) ? $crmContext['subprocess'] : [];
        $process = is_array($crmContext['process'] ?? null) ? $crmContext['process'] : [];

        return [
            ':cid'  => !empty($crmContext['company_id']) ? (int) $crmContext['company_id'] : null,
            ':ptid' => !empty($crmContext['partner_id']) ? (int) $crmContext['partner_id'] : null,
            ':ctid' => !empty($crmContext['contact_id']) ? (int) $crmContext['contact_id'] : null,
            ':tck'  => (($subprocess['type'] ?? '') === 'ticket') ? ($subprocess['id'] ?? null) : null,
            ':tsk'  => (($subprocess['type'] ?? '') === 'task') ? ($subprocess['id'] ?? null) : null,
            ':pid'  => (($process['type'] ?? '') === 'project') ? ($process['id'] ?? null) : null,
            ':crid' => (($process['type'] ?? '') === 'contract') ? ($process['id'] ?? null) : null,
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function buildRecordScopeClause(?int $mailboxId, ?int $ownerId, array &$params): string
    {
        $sql = ' AND `special_access` = 1';
        if ($mailboxId !== null && $mailboxId > 0) {
            $sql .= ' AND `mailbox_id` = :mbx';
            $params[':mbx'] = $mailboxId;
        }
        if ($ownerId !== null && $ownerId > 0) {
            $sql .= ' AND `owner` = :own';
            $params[':own'] = $ownerId;
        }

        return $sql;
    }
}
