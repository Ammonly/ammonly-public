<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Application\Service\Association\EmailPolymorphicRelationBridge;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageDetailDto;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\EmailAssociationRepositoryInterface;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * SQL repository for `{prefix}mod_emails_records` and `{prefix}mod_emails_records_relations`
 * business context associations across tiers (`t1_`, `t2_`, `t3_`).
 */
final readonly class SqlEmailAssociationRepository implements EmailAssociationRepositoryInterface
{
    private const array ALLOWED_RELATION_COLUMNS = [
        'company_id', 'partner_id', 'contact_id', 'project_id', 'contract_id', 'ticket_id', 'task_id',
    ];

    private string $tablePrefix;
    private EmailPolymorphicRelationBridge $polyBridge;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->polyBridge = new EmailPolymorphicRelationBridge($this->pdo, $this->tablePrefix);
    }

    public function findExistingEmailId(
        int $mailboxId,
        ?string $msgId,
        string $fromEmail,
        string $subject,
        ?int $ownerId = null,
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
                . 'AND `special_access` = 1 LIMIT 1'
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

    /** @return array<string, mixed>|null */
    public function loadAssociationRow(int $emailRecordId, ?int $mailboxId = null, ?int $ownerId = null): ?array
    {
        $table = $this->tablePrefix . 'mod_emails_records';
        $params = [':id' => $emailRecordId];
        $scopeSql = $this->buildRecordScopeClause($mailboxId, $ownerId, $params);
        $extraCols = $this->polyBridge->buildRefSelectFragment($table);
        $sql = 'SELECT `company_id`, `contact_id`, `partner_id`, `ticket_id`, '
            . "`project_id`, `contract_id`, `task_id`{$extraCols} "
            . "FROM `{$table}` WHERE `id` = :id{$scopeSql} LIMIT 1";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $this->polyBridge->overlayRelationsTableRefs($emailRecordId, $row) : null;
        } catch (Exception $e) {
            error_log('[SqlEmailAssociationRepository] Failed to load association row: ' . $e->getMessage());
            return null;
        }
    }

    public function updateRelationColumn(
        int $emailRecordId,
        string $column,
        int $recordId,
        ?int $mailboxId = null,
        ?int $ownerId = null,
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

    public function syncPolymorphicSlot(
        int $emailRecordId,
        string $slotKey,
        ?string $targetModule,
        ?int $targetRecordId,
        ?int $mailboxId = null,
        ?int $ownerId = null,
    ): void {
        $params = [];
        $scopeSql = $this->buildRecordScopeClause($mailboxId, $ownerId, $params);
        $this->polyBridge->syncSlot($emailRecordId, $slotKey, $targetModule, $targetRecordId, $scopeSql, $params);
    }

    /** @return array<string, mixed>|null */
    public function fetchGenericTargetSummary(string $targetModule, int $recordId, string $uiType): ?array
    {
        return $this->polyBridge->fetchGenericTargetSummary($targetModule, $recordId, $uiType);
    }

    public function executeUnlink(
        int $emailId,
        string $relationType,
        ?int $mailboxId = null,
        ?int $ownerId = null,
    ): void {
        $table = $this->tablePrefix . 'mod_emails_records';
        $scopeParams = [];
        $scopeSql = $this->buildRecordScopeClause($mailboxId, $ownerId, $scopeParams);
        $params = [':id' => $emailId] + $scopeParams;
        $sql = match ($relationType) {
            'company'    => "UPDATE `{$table}` SET `company_id` = NULL WHERE `id` = :id{$scopeSql}",
            'partner'    => "UPDATE `{$table}` SET `partner_id` = NULL WHERE `id` = :id{$scopeSql}",
            'supplier'   => null,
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
        if ($sql !== null) {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
        }
        $this->polyBridge->clearSlotsForRelationType($emailId, $relationType, $scopeSql, $scopeParams);
    }

    /** @param array<string, mixed> $crmContext */
    public function persistAssociations(
        ?int $existingId,
        int $mailboxId,
        MailMessageDetailDto $detail,
        array $crmContext,
        int $userId,
    ): int {
        $table = $this->tablePrefix . 'mod_emails_records';
        $relParams = $this->extractRelationParams($crmContext);
        $actorId = $userId > 0 ? $userId : 1;
        $scopeParams = [];
        $scopeSql = $this->buildRecordScopeClause($mailboxId, $actorId, $scopeParams);

        if ($existingId !== null && $existingId > 0) {
            $stmt = $this->pdo->prepare(
                "UPDATE `{$table}` SET `company_id` = :cid, `partner_id` = :ptid, `contact_id` = :ctid, "
                . '`ticket_id` = :tck, `task_id` = :tsk, `project_id` = :pid, `contract_id` = :crid '
                . 'WHERE `id` = :id AND `mailbox_id` = :mbx AND `owner` = :own'
            );
            $stmt->execute($relParams + [':id' => $existingId, ':mbx' => $mailboxId, ':own' => $actorId]);
            $this->polyBridge->syncAllContextSlots($existingId, $crmContext, $scopeSql, $scopeParams);

            return $existingId;
        }

        $summary = $detail->summary;
        $to = !empty($summary->to) ? (string) $summary->to[0] : '';
        $subject = mb_substr($summary->subject !== '' ? $summary->subject : '(No Subject)', 0, 255);
        $fromEmail = mb_substr(strtolower(trim(trim($summary->fromEmail), '<>')), 0, 128);
        $fromName = $summary->fromName !== '' ? mb_substr($summary->fromName, 0, 128) : null;
        $nowExpr = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite'
            ? "datetime('now')"
            : 'NOW()';
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$table}` (`subject`, `from_email`, `from_name`, `to_email`, `body_html`, `body_text`, "
            . '`message_id`, `mailbox_id`, `company_id`, `partner_id`, `contact_id`, `ticket_id`, `task_id`, '
            . '`project_id`, `contract_id`, `email_status`, `direction`, `received_at`, '
            . '`owner`, `created_by`, `special_access`) '
            . 'VALUES (:sub, :frm, :fnm, :to, :bhtml, :btxt, :mid, :mbx, :cid, :ptid, :ctid, :tck, :tsk, '
            . ":pid, :crid, 'received', 'inbound', {$nowExpr}, :own, :crb, 1)"
        );
        $stmt->execute($relParams + [
            ':sub' => $subject, ':frm' => $fromEmail, ':fnm' => $fromName, ':to' => mb_substr($to, 0, 255),
            ':bhtml' => $detail->htmlBody !== '' ? $detail->htmlBody : null,
            ':btxt' => $detail->textBody !== '' ? $detail->textBody : null,
            ':mid' => $summary->messageId !== null ? mb_substr($summary->messageId, 0, 255) : null,
            ':mbx' => $mailboxId, ':own' => $actorId, ':crb' => $actorId,
        ]);

        $savedId = (int) $this->pdo->lastInsertId();
        $this->polyBridge->syncAllContextSlots($savedId, $crmContext, $scopeSql, $scopeParams);

        return $savedId;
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

    /** @param array<string, mixed> $params */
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
