<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Support\Tickets\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Infrastructure\Repository\CoOwnerTableWriter;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use InvalidArgumentException;
use PDO;

/**
 * Infrastructure SQL repository for Ticket Split queries, child ticket insertion,
 * contact copying, and email/comment relinking.
 */
final readonly class SqlTicketSplitRepository
{
    private const string COL_SPECIAL_ACCESS = 'special_access';
    private const string COL_TICKET_ID = 'ticket_id';
    private const string COL_TARGET_RECORD_ID = 'target_record_id';
    private const string SQL_AND_ACTIVE = ' AND `special_access` = 1';
    private const string SUFFIX_COMMENTS_TABLE = 'mod_comments_records';

    public function __construct(private PDO $pdo)
    {
    }

    /** @return array<string, mixed>|null */
    public function fetchTicket(string $tableName, int $ticketId): ?array
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName);
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $safeTable));
        if ($cols === []) {
            return null;
        }
        $quotedTable = SqlIdentifierValidator::quote($safeTable);
        $physicalCols = array_values(array_filter(
            $cols,
            static fn(string $c): bool => $c !== CoOwnerSnapshotColumn::COLUMN
        ));
        $exprs = array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $physicalCols);
        $exprs[] = (new CoOwnerSnapshotColumn())->selectOrNull($this->pdo, $safeTable, $quotedTable);
        $colSql = implode(', ', $exprs);
        $accessSql = in_array(self::COL_SPECIAL_ACCESS, $cols, true) ? self::SQL_AND_ACTIVE : '';
        $stmt = $this->pdo->prepare("SELECT {$colSql} FROM {$quotedTable} WHERE `id` = :id{$accessSql} LIMIT 1");
        $stmt->execute([':id' => $ticketId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function fetchTicketEmail(string $tierPrefix, int $sourceTicketId, int $emailId): ?array
    {
        $emailTable = $this->assertTierPrefix($tierPrefix) . 'mod_emails_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $emailTable, self::COL_TICKET_ID)) {
            return null;
        }
        $quotedTable = SqlIdentifierValidator::quote($emailTable);
        $accessSql = SqlTableSchemaHelper::hasColumn($this->pdo, $emailTable, self::COL_SPECIAL_ACCESS)
            ? self::SQL_AND_ACTIVE
            : '';
        $stmt = $this->pdo->prepare(
            "SELECT `subject`, `body_text`, `body_html` FROM {$quotedTable} "
            . "WHERE `id` = :id AND `ticket_id` = :tid{$accessSql} LIMIT 1"
        );
        $stmt->execute([':id' => $emailId, ':tid' => $sourceTicketId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function fetchTicketComment(string $tierPrefix, int $sourceTicketId, int $commentId): ?string
    {
        $commentTable = $this->assertTierPrefix($tierPrefix) . self::SUFFIX_COMMENTS_TABLE;
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $commentTable, 'content')) {
            return null;
        }
        $quotedTable = SqlIdentifierValidator::quote($commentTable);
        $accessSql = SqlTableSchemaHelper::hasColumn($this->pdo, $commentTable, self::COL_SPECIAL_ACCESS)
            ? self::SQL_AND_ACTIVE
            : '';
        $hasPoly = SqlTableSchemaHelper::hasColumn($this->pdo, $commentTable, self::COL_TARGET_RECORD_ID);
        $ownerCond = $hasPoly
            ? "(`ticket_id` = :tid OR (`target_module` = 'tickets' AND `target_record_id` = :tid2))"
            : '`ticket_id` = :tid';
        $params = $hasPoly
            ? [':id' => $commentId, ':tid' => $sourceTicketId, ':tid2' => $sourceTicketId]
            : [':id' => $commentId, ':tid' => $sourceTicketId];

        $stmt = $this->pdo->prepare(
            "SELECT `content` FROM {$quotedTable} WHERE `id` = :id AND {$ownerCond}{$accessSql} LIMIT 1"
        );
        $stmt->execute($params);
        $content = $stmt->fetchColumn();

        return is_string($content) ? $content : null;
    }

    /**
     * @param array<string, mixed> $parentTicket
     * @param array<string, mixed> $childAttributes
     */
    public function insertChildTicketRecord(
        string $tableName,
        array $parentTicket,
        array $childAttributes
    ): int {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName);
        $quotedTable = SqlIdentifierValidator::quote($safeTable);
        $hasSyncCol = SqlTableSchemaHelper::hasColumn($this->pdo, $safeTable, 'is_sync_enabled');
        $syncColSql = $hasSyncCol ? ', `is_sync_enabled`' : '';
        $syncValSql = $hasSyncCol ? ', :is_sync_enabled' : '';

        $stmt = $this->pdo->prepare(
            "INSERT INTO {$quotedTable}
             (`ticket_no`, `subject`, `ticket_type`, `ticket_status`, `category`, `priority`,
              `urgency`, `impact`, `company_id`, `contract_id`, `parent_id`, `channel`,
              `description`, `created_by`, `owner`, `special_access`{$syncColSql})
             VALUES
             (:ticket_no, :subject, :ticket_type, :ticket_status, :category, :priority,
              :urgency, :impact, :company_id, :contract_id, :parent_id, :channel,
              :description, :created_by, :owner, 1{$syncValSql})"
        );
        $emailId = (int) ($childAttributes['email_id'] ?? 0);
        $ownerId = (int) ($childAttributes['owner_id'] ?? 1);
        $params = [
            ':ticket_no'     => (string) $childAttributes['ticket_no'],
            ':subject'       => mb_substr((string) $childAttributes['subject'], 0, 255),
            ':ticket_type'   => (string) $childAttributes['ticket_type'],
            ':ticket_status' => (string) ($childAttributes['ticket_status'] ?? 'verification'),
            ':category'      => (string) $childAttributes['category'],
            ':priority'      => (string) $childAttributes['priority'],
            ':urgency'       => (string) ($parentTicket['urgency'] ?? 'medium'),
            ':impact'        => (string) ($parentTicket['impact'] ?? 'user'),
            ':company_id'    => (int) $childAttributes['company_id'],
            ':contract_id'   => $childAttributes['contract_id'] ?? null,
            ':parent_id'     => (int) $childAttributes['source_ticket_id'],
            ':channel'       => $emailId > 0 ? 'email' : (string) ($parentTicket['channel'] ?? 'portal'),
            ':description'   => (string) $childAttributes['description'],
            ':created_by'    => $ownerId,
            ':owner'         => $ownerId,
        ];
        if ($hasSyncCol) {
            $params[':is_sync_enabled'] = (int) ($childAttributes['sync_enabled'] ?? 0);
        }
        $stmt->execute($params);
        $newId = (int) $this->pdo->lastInsertId();
        if (!empty($parentTicket['co_owners'])) {
            (new CoOwnerTableWriter($this->pdo))
                ->replaceForRecordsTable($safeTable, $newId, $parentTicket['co_owners']);
        }

        return $newId;
    }

    public function copyTicketContacts(string $tierPrefix, int $sourceTicketId, int $newTicketId): void
    {
        $pivot = $this->assertTierPrefix($tierPrefix) . 'rel_tickets_contacts_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $pivot, self::COL_TICKET_ID)) {
            return;
        }
        $quotedPivot = SqlIdentifierValidator::quote($pivot);
        $verb = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'INSERT OR IGNORE INTO'
            : 'INSERT IGNORE INTO';
        $stmt = $this->pdo->prepare(
            "{$verb} {$quotedPivot} (`ticket_id`, `contact_id`, `role`)
             SELECT :new_ticket_id, `contact_id`, `role`
             FROM {$quotedPivot}
             WHERE `ticket_id` = :source_ticket_id"
        );
        $stmt->execute([
            ':new_ticket_id'    => $newTicketId,
            ':source_ticket_id' => $sourceTicketId,
        ]);
    }

    public function relinkEmailToSplitTicket(
        string $tierPrefix,
        int $emailId,
        int $sourceTicketId,
        int $newTicketId
    ): void {
        $table = $this->assertTierPrefix($tierPrefix) . 'mod_emails_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_TICKET_ID)) {
            return;
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $stmt = $this->pdo->prepare(
            "UPDATE {$quotedTable} SET `ticket_id` = :tid WHERE `id` = :eid AND `ticket_id` = :source_tid"
        );
        $stmt->execute([':tid' => $newTicketId, ':eid' => $emailId, ':source_tid' => $sourceTicketId]);
    }

    public function relinkCommentToSplitTicket(
        string $tierPrefix,
        int $commentId,
        int $sourceTicketId,
        int $newTicketId
    ): void {
        $table = $this->assertTierPrefix($tierPrefix) . self::SUFFIX_COMMENTS_TABLE;
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_TICKET_ID)) {
            return;
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $hasPoly = SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_TARGET_RECORD_ID);
        $sql = $hasPoly
            ? "UPDATE {$quotedTable} SET `ticket_id` = :tid, `target_record_id` = :tid2, `subprocess_ref` = :sref "
              . 'WHERE `id` = :cid AND (`ticket_id` = :stid '
              . "OR (`target_module` = 'tickets' AND `target_record_id` = :stid2))"
            : "UPDATE {$quotedTable} SET `ticket_id` = :tid WHERE `id` = :cid AND `ticket_id` = :stid";
        $params = $hasPoly
            ? [
                ':tid'   => $newTicketId,
                ':tid2'  => $newTicketId,
                ':sref'  => "tickets:{$newTicketId}",
                ':cid'   => $commentId,
                ':stid'  => $sourceTicketId,
                ':stid2' => $sourceTicketId,
            ]
            : [':tid' => $newTicketId, ':cid' => $commentId, ':stid' => $sourceTicketId];
        $this->pdo->prepare($sql)->execute($params);
    }

    public function insertSplitSystemComment(string $tierPrefix, int $ticketId, string $text, int $actorId): void
    {
        $table = $this->assertTierPrefix($tierPrefix) . self::SUFFIX_COMMENTS_TABLE;
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_TICKET_ID)) {
            return;
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $uid = max(1, $actorId);
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $table, self::COL_TARGET_RECORD_ID)) {
            $this->pdo->prepare(
                "INSERT INTO {$quotedTable} (`target_module`, `target_record_id`, `ticket_id`, `subprocess_ref`, "
                . '`content`, `created_by`, `owner`, `special_access`) '
                . "VALUES ('tickets', :tid, :tid2, :sref, :cnt, :uid, :uid2, 1)"
            )->execute([
                ':tid' => $ticketId, ':tid2' => $ticketId, ':sref' => "tickets:{$ticketId}",
                ':cnt' => $text, ':uid' => $uid, ':uid2' => $uid,
            ]);

            return;
        }
        $this->pdo->prepare(
            "INSERT INTO {$quotedTable} (`ticket_id`, `content`, `created_by`, `owner`, `special_access`) "
            . 'VALUES (:tid, :cnt, :uid, :uid2, 1)'
        )->execute([':tid' => $ticketId, ':cnt' => $text, ':uid' => $uid, ':uid2' => $uid]);
    }

    private function assertTierPrefix(string $tierPrefix): string
    {
        if (!TierRegistry::isValidPrefix((string) ($tierPrefix))) {
            throw new InvalidArgumentException("Invalid tier prefix: {$tierPrefix}");
        }

        return $tierPrefix;
    }
}
