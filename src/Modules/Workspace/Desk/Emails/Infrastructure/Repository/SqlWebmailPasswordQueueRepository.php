<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Queue\Application\Service\UserBackgroundTaskFeedService;
use PDO;

/**
 * SQL Persistence Repository for Dual-Envelope Queued Webmail Password Transitions across Tiers.
 */
final readonly class SqlWebmailPasswordQueueRepository
{
    private const string TS_MICRO = 'Y-m-d H:i:s.u';

    public function __construct(
        private PDO $pdo,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchActivePasswordQueueRows(string $tablePrefix, string $jobType, int $userId): array
    {
        $prefix = SqlIdentifierValidator::assertIdentifier($tablePrefix);
        $queueTable = $prefix . 'mod_queue_records';
        if ($userId <= 0 || !SqlTableSchemaHelper::tableExists($this->pdo, $queueTable)) {
            return [];
        }
        $quoted = SqlIdentifierValidator::quote($queueTable);
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `label`, `status`, `payload`, `created_at` FROM {$quoted} "
            . 'WHERE `job_type` = :jtype AND `owner` = :uid AND `special_access` = 1 '
            . "AND `status` IN ('pending', 'running', 'processing', 'queued_control_plane') "
            . 'ORDER BY `id` DESC LIMIT 10'
        );
        $stmt->execute([':jtype' => $jobType, ':uid' => $userId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function stagePendingMailboxEnvelope(
        string $tablePrefix,
        int $mailboxId,
        ?string $encryptedPending,
        string $requestUuid,
        int $expiresAtUnix,
    ): void {
        $prefix = SqlIdentifierValidator::assertIdentifier($tablePrefix);
        $quoted = SqlIdentifierValidator::quote($prefix . 'mod_user_mailboxes_records');
        $this->pdo->prepare(
            "UPDATE {$quoted} SET `pending_password_encrypted` = :enc, "
            . '`pending_password_request_uuid` = :uuid, `pending_password_expires_at` = :exp WHERE `id` = :id'
        )->execute([
            ':enc'  => $encryptedPending,
            ':uuid' => $requestUuid,
            ':exp'  => gmdate(self::TS_MICRO, $expiresAtUnix),
            ':id'   => $mailboxId,
        ]);
    }

    public function insertControlPlaneQueueRecord(
        string $tablePrefix,
        string $jobType,
        string $label,
        string $payloadJson,
        int $userId,
    ): int {
        $prefix = SqlIdentifierValidator::assertIdentifier($tablePrefix);
        $rawTable = $prefix . 'mod_queue_records';
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $rawTable)) {
            return 0;
        }
        $quoted = SqlIdentifierValidator::quote($rawTable);
        $now = gmdate(self::TS_MICRO);
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$quoted} (`job_type`, `label`, `name`, `status`, `payload`, `progress_percent`, "
            . '`total_items`, `processed_items`, `attempts`, `max_attempts`, `special_access`, '
            . '`created_at`, `updated_at`, `created_by`, `owner`) '
            . 'VALUES (:jtype, :label, :name, :status, :payload, 15, 1, 0, 0, 1, 1, :now, :upd, :creator, :owner)'
        );
        $stmt->execute([
            ':jtype'   => $jobType,
            ':label'   => mb_substr($label, 0, 128),
            ':name'    => mb_substr($label, 0, 128),
            ':status'  => UserBackgroundTaskFeedService::STATUS_QUEUED_CONTROL_PLANE,
            ':payload' => $payloadJson,
            ':now'     => $now,
            ':upd'     => $now,
            ':creator' => $userId,
            ':owner'   => $userId,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @return array<string, mixed>|null */
    public function fetchMailboxPendingRow(
        string $tablePrefix,
        int $mailboxId,
        bool $forUpdate = false,
    ): ?array {
        $prefix = SqlIdentifierValidator::assertIdentifier($tablePrefix);
        $rawTable = $prefix . 'mod_user_mailboxes_records';
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $rawTable)) {
            return null;
        }
        $quoted = SqlIdentifierValidator::quote($rawTable);
        $lockSql = ($forUpdate && $this->isMysqlDriver()) ? ' FOR UPDATE' : '';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `email`, `owner`, `username`, `smtp_username`, `pending_password_encrypted`, "
            . "`pending_password_request_uuid`, `pending_password_expires_at` "
            . "FROM {$quoted} WHERE `id` = :id LIMIT 1{$lockSql}"
        );
        $stmt->execute([':id' => $mailboxId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function promoteAutologinAndScrubPending(
        string $tablePrefix,
        int $mailboxId,
        string $newAutologinCipher,
    ): void {
        $prefix = SqlIdentifierValidator::assertIdentifier($tablePrefix);
        $quoted = SqlIdentifierValidator::quote($prefix . 'mod_user_mailboxes_records');
        $stmt = $this->pdo->prepare(
            "UPDATE {$quoted} SET `password` = :pwd, "
            . '`smtp_password` = CASE WHEN `smtp_username` IS NULL OR `smtp_username` = `username` '
            . 'THEN :smtp_pwd ELSE `smtp_password` END, '
            . '`pending_password_encrypted` = NULL, `pending_password_request_uuid` = NULL, '
            . "`pending_password_expires_at` = NULL, `sync_status` = 'ok' WHERE `id` = :id"
        );
        $stmt->execute([
            ':pwd'      => $newAutologinCipher,
            ':smtp_pwd' => $newAutologinCipher,
            ':id'       => $mailboxId,
        ]);
    }

    public function scrubPendingPasswordColumns(string $tablePrefix, int $mailboxId): void
    {
        $prefix = SqlIdentifierValidator::assertIdentifier($tablePrefix);
        $quoted = SqlIdentifierValidator::quote($prefix . 'mod_user_mailboxes_records');
        $this->pdo->prepare(
            "UPDATE {$quoted} SET `pending_password_encrypted` = NULL, "
            . '`pending_password_request_uuid` = NULL, `pending_password_expires_at` = NULL WHERE `id` = :id'
        )->execute([':id' => $mailboxId]);
    }

    public function finalizeQueueRecord(
        string $tablePrefix,
        int $queueJobId,
        string $email,
        bool $succeeded,
        string $errorMsg,
    ): void {
        $prefix = SqlIdentifierValidator::assertIdentifier($tablePrefix);
        $rawTable = $prefix . 'mod_queue_records';
        if ($queueJobId <= 0 || !SqlTableSchemaHelper::tableExists($this->pdo, $rawTable)) {
            return;
        }
        $quoted = SqlIdentifierValidator::quote($rawTable);
        $now = gmdate(self::TS_MICRO);
        if ($succeeded) {
            $hasUrlCol = SqlTableSchemaHelper::hasColumn($this->pdo, $rawTable, 'result_url');
            $urlSql = $hasUrlCol ? ", `result_url` = '/mail'" : '';
            $this->pdo->prepare(
                "UPDATE {$quoted} SET `status` = 'completed', `progress_percent` = 100, "
                . '`processed_items` = 1, `total_items` = 1, `completed_at` = :now, '
                . "`output_log` = :log{$urlSql}, `error_message` = NULL WHERE `id` = :id"
            )->execute([
                ':now' => $now,
                ':log' => sprintf('Password changed on mail server for %s.', $email),
                ':id'  => $queueJobId,
            ]);
        } else {
            $this->pdo->prepare(
                "UPDATE {$quoted} SET `status` = 'failed', `failed_at` = :now, "
                . '`error_message` = :err WHERE `id` = :id'
            )->execute([
                ':now' => $now,
                ':err' => mb_substr($errorMsg, 0, 500),
                ':id'  => $queueJobId,
            ]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchPendingLocalOutboxRequests(AppTier $tier, string $moduleName, int $limit = 25): array
    {
        $outboxTable = $tier->coreTable('sync_outbox');
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $outboxTable)) {
            return [];
        }
        $clamped = max(1, min(100, $limit));
        $quoted = SqlIdentifierValidator::quote($outboxTable);
        $stmt = $this->pdo->prepare(
            "SELECT `event_uuid`, `payload_json` FROM {$quoted} "
            . "WHERE `module_name` = :mod AND `status` = 'pending' AND `special_access` = 1 "
            . "ORDER BY `id` ASC LIMIT {$clamped}"
        );
        $stmt->execute([':mod' => $moduleName]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findPanelServerPasswordIntegrationId(int $serverId): ?int
    {
        if ($serverId <= 0) {
            return null;
        }
        $panelServers = AppTier::from('panel')->moduleTable('mail_servers');
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $panelServers);
        if (!isset($cols['password_integration_id']) && !in_array('password_integration_id', $cols, true)) {
            return null;
        }
        $quoted = SqlIdentifierValidator::quote($panelServers);
        $stmt = $this->pdo->prepare(
            "SELECT `password_integration_id` FROM {$quoted} WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $serverId]);
        $val = $stmt->fetchColumn();

        return is_numeric($val) && (int) $val > 0 ? (int) $val : null;
    }

    private function isMysqlDriver(): bool
    {
        return strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'mysql';
    }
}
