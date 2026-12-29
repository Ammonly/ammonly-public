<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\WebmailMailboxSettingsRepositoryInterface;
use PDO;
use PDOStatement;

/**
 * SQL implementation for mailbox settings, per-user defaults, ordering, and CONDSTORE sync state persistence.
 */
final readonly class SqlWebmailMailboxSettingsRepository implements WebmailMailboxSettingsRepositoryInterface
{
    private const string TABLE_MAILBOXES = 'mod_user_mailboxes_records';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    public function updateGlobalMailboxSettings(
        int $mailboxId,
        array $baseFields,
        array $smimeFields = [],
        ?int $requireMfaUnlock = null,
    ): bool {
        $table = $this->mailboxTable();
        $quotedTable = SqlIdentifierValidator::quote($table);
        $params = [
            ':id'                  => $mailboxId,
            ':from_name'           => $baseFields['from_name'],
            ':smtp_reply_to_email' => $baseFields['smtp_reply_to_email'],
            ':folder_sent'         => $baseFields['folder_sent'],
            ':folder_drafts'       => $baseFields['folder_drafts'],
            ':folder_trash'        => $baseFields['folder_trash'],
            ':folder_spam'         => $baseFields['folder_spam'],
            ':folder_archive'      => $baseFields['folder_archive'],
            ':signature_html'      => $baseFields['signature_html'],
            ':is_default'          => $baseFields['is_default'],
            ':default_for_users'   => $baseFields['default_for_users'],
            ':show_badge'          => $baseFields['show_badge'],
            ':notify_new_mail'     => $baseFields['notify_new_mail'],
        ];

        $smimeSql = $this->buildSmimeClauses($table, $smimeFields, $params);
        $mfaSql = $this->buildMfaUnlockClause($table, $requireMfaUnlock, $params);
        $nowSql = $this->currentTimestampSql();
        $limitSql = $this->limitOneSql();
        $sql = "UPDATE {$quotedTable} SET "
            . '`from_name` = :from_name, `smtp_reply_to_email` = :smtp_reply_to_email, '
            . '`folder_sent` = :folder_sent, `folder_drafts` = :folder_drafts, '
            . '`folder_trash` = :folder_trash, `folder_spam` = :folder_spam, '
            . '`folder_archive` = :folder_archive, `signature_html` = :signature_html, '
            . '`is_default` = :is_default, `default_for_users` = :default_for_users, '
            . '`show_badge` = :show_badge, `notify_new_mail` = :notify_new_mail'
            . $smimeSql
            . $mfaSql
            . ", `updated_at` = {$nowSql} WHERE `id` = :id{$limitSql}";

        $stmt = $this->pdo->prepare($sql);

        return $stmt instanceof PDOStatement && $stmt->execute($params);
    }

    public function resetOwnerDefaultMailboxes(int $userId): void
    {
        $quotedTable = SqlIdentifierValidator::quote($this->mailboxTable());
        $stmt = $this->pdo->prepare("UPDATE {$quotedTable} SET `is_default` = 0 WHERE `owner` = :user_id");
        if ($stmt instanceof PDOStatement) {
            $stmt->execute([':user_id' => $userId]);
        }
    }

    public function updateDefaultForUsers(int $mailboxId, ?string $encodedUserIds): void
    {
        $quotedTable = SqlIdentifierValidator::quote($this->mailboxTable());
        $limitSql = $this->limitOneSql();
        $stmt = $this->pdo->prepare(
            "UPDATE {$quotedTable} SET `default_for_users` = :val WHERE `id` = :id{$limitSql}"
        );
        if ($stmt instanceof PDOStatement) {
            $stmt->execute([':val' => $encodedUserIds, ':id' => $mailboxId]);
        }
    }

    public function updateMailboxesSortOrder(array $orderedMailboxIds): void
    {
        if ($orderedMailboxIds === []) {
            return;
        }
        $quotedTable = SqlIdentifierValidator::quote($this->mailboxTable());
        $limitSql = $this->limitOneSql();
        $stmt = $this->pdo->prepare("UPDATE {$quotedTable} SET `sort_order` = :order WHERE `id` = :id{$limitSql}");
        if (!$stmt instanceof PDOStatement) {
            return;
        }
        $order = 10;
        foreach ($orderedMailboxIds as $mboxId) {
            $stmt->execute([':order' => $order, ':id' => $mboxId]);
            $order += 10;
        }
    }

    public function updateMailboxSyncCheckpoint(
        int $mailboxId,
        ?int $highestModseq,
        ?int $uidNext,
        ?int $uidValidity,
    ): void {
        $quotedTbl = SqlIdentifierValidator::quote($this->mailboxTable());
        $nowSql = $this->currentTimestampSql();
        $sql = "UPDATE {$quotedTbl} SET `highest_modseq` = :modseq, `uid_next` = :uid_next, "
            . "`uid_validity` = :validity, `sync_status` = \"ok\", `last_sync_at` = {$nowSql} "
            . 'WHERE `id` = :id';
        $stmt = $this->pdo->prepare($sql);
        if ($stmt instanceof PDOStatement) {
            $stmt->execute([
                ':modseq'   => $highestModseq,
                ':uid_next' => $uidNext,
                ':validity' => $uidValidity,
                ':id'       => $mailboxId,
            ]);
        }
    }

    public function updateMailboxSyncStatus(int $mailboxId, string $status): void
    {
        $quotedTbl = SqlIdentifierValidator::quote($this->mailboxTable());
        $stmt = $this->pdo->prepare("UPDATE {$quotedTbl} SET `sync_status` = :status WHERE `id` = :id");
        if ($stmt instanceof PDOStatement) {
            $stmt->execute([':status' => $status, ':id' => $mailboxId]);
        }
    }

    /**
     * @param array<string, mixed> $smimeFields
     * @param array<string, mixed> $params
     */
    private function buildSmimeClauses(string $rawTable, array $smimeFields, array &$params): string
    {
        if ($smimeFields === [] || !$this->hasOptionalColumn($rawTable, 'smime_cert_pem')) {
            return '';
        }
        $clauses = [
            '`smime_cert_pem` = :smime_cert_pem',
            '`smime_sign_default` = :smime_sign_default',
        ];
        $params[':smime_cert_pem'] = $smimeFields['smime_cert_pem'] ?? null;
        $params[':smime_sign_default'] = (int) ($smimeFields['smime_sign_default'] ?? 0);

        if (isset($smimeFields['smime_private_key_encrypted'])) {
            $clauses[] = '`smime_private_key_encrypted` = :smime_key_enc';
            $params[':smime_key_enc'] = $smimeFields['smime_private_key_encrypted'];
        }
        if (isset($smimeFields['smime_passphrase_encrypted'])) {
            $clauses[] = '`smime_passphrase_encrypted` = :smime_pass_enc';
            $params[':smime_pass_enc'] = $smimeFields['smime_passphrase_encrypted'];
        }

        return ', ' . implode(', ', $clauses);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function buildMfaUnlockClause(string $rawTable, ?int $requireMfaUnlock, array &$params): string
    {
        if ($requireMfaUnlock === null || !$this->hasOptionalColumn($rawTable, 'require_mfa_unlock')) {
            return '';
        }
        $params[':require_mfa_unlock'] = $requireMfaUnlock;

        return ', `require_mfa_unlock` = :require_mfa_unlock';
    }

    private function hasOptionalColumn(string $rawTable, string $columnName): bool
    {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            return true;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);

        return isset($cols[$columnName]) || in_array($columnName, $cols, true);
    }

    private function mailboxTable(): string
    {
        return $this->tablePrefix . self::TABLE_MAILBOXES;
    }

    private function isSqlite(): bool
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    private function limitOneSql(): string
    {
        return $this->isSqlite() ? '' : ' LIMIT 1';
    }

    private function currentTimestampSql(): string
    {
        return $this->isSqlite() ? 'CURRENT_TIMESTAMP' : 'CURRENT_TIMESTAMP(6)';
    }
}
