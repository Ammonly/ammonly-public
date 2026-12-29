<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Domain\Repository\MailServerSyncRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * SQL repository persisting synchronized `mail_servers` records across `p_`, `c_`, and `h_` prefixes.
 */
final readonly class SqlMailServerSyncRepository implements MailServerSyncRepositoryInterface
{
    private const array PANEL_BASE_COLUMNS = [
        'id', 'name', 'code', 'imap_host', 'imap_port', 'imap_encryption',
        'smtp_host', 'smtp_port', 'smtp_encryption', 'sieve_enabled', 'sieve_host',
        'sieve_port', 'sieve_encryption', 'oauth_integration_id', 'require_tls',
        'allow_self_signed', 'is_public_for_users', 'is_default', 'spf_status',
        'dkim_status', 'dmarc_status', 'description', 'is_active', 'status', 'special_access',
    ];

    private const array OPTIONAL_PASSWORD_COLUMNS = [
        'password_integration_id',
        'password_change_enabled',
    ];

    public function __construct(private PDO $pdo)
    {
    }

    public function hasTierMailServersTable(AppTier $tier): bool
    {
        return SqlTableSchemaHelper::getTableColumns($this->pdo, $tier->moduleTable('mail_servers')) !== [];
    }

    /** @return array<string, mixed>|null */
    public function findPanelMailServerById(int $recordId): ?array
    {
        $panelTier = AppTier::from('panel');
        $rawTable = $panelTier->moduleTable('mail_servers');
        $tableCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        if ($tableCols === []) {
            return null;
        }

        $selectCols = self::PANEL_BASE_COLUMNS;
        foreach (self::OPTIONAL_PASSWORD_COLUMNS as $optCol) {
            if ($this->hasColumn($tableCols, $optCol)) {
                $selectCols[] = $optCol;
            }
        }
        $cols = implode(', ', array_map(
            static fn(string $c): string => SqlIdentifierValidator::quote($c),
            $selectCols
        ));
        $quotedTable = SqlIdentifierValidator::quote($rawTable);
        $stmt = $this->pdo->prepare("SELECT {$cols} FROM {$quotedTable} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $recordId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, int|string> */
    public function applyDeleteOnTier(AppTier $targetTier, int $recordId): array
    {
        if (!$this->hasTierMailServersTable($targetTier)) {
            return ['status' => 'skipped_missing_table', 'record_id' => $recordId];
        }
        $quotedServers = SqlIdentifierValidator::quote($targetTier->moduleTable('mail_servers'));
        if ($this->hasReferencingMailboxes($targetTier, $recordId)) {
            $stmt = $this->pdo->prepare(
                "UPDATE {$quotedServers} SET `is_active` = 0, `status` = 'inactive', `special_access` = 3 "
                . 'WHERE `id` = :id'
            );
            $stmt->execute([':id' => $recordId]);

            return ['status' => 'archived_in_use', 'record_id' => $recordId];
        }

        $stmt = $this->pdo->prepare("DELETE FROM {$quotedServers} WHERE `id` = :id");
        $stmt->execute([':id' => $recordId]);

        return ['status' => 'deleted', 'record_id' => $recordId];
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, int|string>
     */
    public function applyUpsertOnTier(AppTier $targetTier, int $recordId, array $record): array
    {
        $rawTable = $targetTier->moduleTable('mail_servers');
        $tableCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        if ($tableCols === []) {
            return ['status' => 'skipped_missing_table', 'record_id' => $recordId];
        }
        $hasPwdCols = $this->hasColumn($tableCols, 'password_integration_id')
            && $this->hasColumn($tableCols, 'password_change_enabled');

        $quotedTbl = SqlIdentifierValidator::quote($rawTable);
        $code = mb_substr(trim((string) ($record['code'] ?? ('server_' . $recordId))), 0, 64);
        $this->resolveCodeCollision($quotedTbl, $recordId, $code);
        $params = $this->buildNormalizedParams($targetTier, $recordId, $code, $record, $hasPwdCols);

        $existsStmt = $this->pdo->prepare("SELECT `id` FROM {$quotedTbl} WHERE `id` = :id LIMIT 1");
        $existsStmt->execute([':id' => $recordId]);
        $exists = $existsStmt->fetchColumn() !== false;

        $sql = $exists
            ? $this->buildUpdateSql($quotedTbl, $hasPwdCols)
            : $this->buildInsertSql($quotedTbl, $hasPwdCols);
        $this->pdo->prepare($sql)->execute($params);

        return ['status' => $exists ? 'updated' : 'created', 'record_id' => $recordId];
    }

    private function buildUpdateSql(string $quotedTbl, bool $hasPwdCols): string
    {
        $pwdFragment = $hasPwdCols
            ? '`password_integration_id` = :password_id, `password_change_enabled` = :password_enabled, '
            : '';

        return "UPDATE {$quotedTbl} SET `name` = :name, `code` = :code, `imap_host` = :imap_host, "
            . '`imap_port` = :imap_port, `imap_encryption` = :imap_encryption, `smtp_host` = :smtp_host, '
            . '`smtp_port` = :smtp_port, `smtp_encryption` = :smtp_encryption, `sieve_enabled` = :sieve_enabled, '
            . '`sieve_host` = :sieve_host, `sieve_port` = :sieve_port, `sieve_encryption` = :sieve_encryption, '
            . '`oauth_integration_id` = :oauth_id, ' . $pwdFragment . '`require_tls` = :require_tls, '
            . '`allow_self_signed` = :allow_self_signed, `is_public_for_users` = :is_public, '
            . '`is_default` = :is_default, `spf_status` = :spf_status, `dkim_status` = :dkim_status, '
            . '`dmarc_status` = :dmarc_status, `description` = :description, `is_active` = :is_active, '
            . '`status` = :status, `special_access` = :special_access WHERE `id` = :id';
    }

    private function buildInsertSql(string $quotedTbl, bool $hasPwdCols): string
    {
        $pwdCols = $hasPwdCols ? '`password_integration_id`, `password_change_enabled`, ' : '';
        $pwdVals = $hasPwdCols ? ':password_id, :password_enabled, ' : '';

        return "INSERT INTO {$quotedTbl} (`id`, `name`, `code`, `imap_host`, `imap_port`, `imap_encryption`, "
            . '`smtp_host`, `smtp_port`, `smtp_encryption`, `sieve_enabled`, `sieve_host`, `sieve_port`, '
            . '`sieve_encryption`, `oauth_integration_id`, ' . $pwdCols . '`require_tls`, `allow_self_signed`, '
            . '`is_public_for_users`, `is_default`, `spf_status`, `dkim_status`, `dmarc_status`, `description`, '
            . '`is_active`, `status`, `special_access`, `created_by`, `owner`) '
            . 'VALUES (:id, :name, :code, :imap_host, :imap_port, :imap_encryption, :smtp_host, :smtp_port, '
            . ':smtp_encryption, :sieve_enabled, :sieve_host, :sieve_port, :sieve_encryption, :oauth_id, '
            . $pwdVals . ':require_tls, :allow_self_signed, :is_public, :is_default, :spf_status, :dkim_status, '
            . ':dmarc_status, :description, :is_active, :status, :special_access, 1, 1)';
    }

    private function hasReferencingMailboxes(AppTier $targetTier, int $recordId): bool
    {
        $mailboxesTable = $targetTier->moduleTable('user_mailboxes');
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $mailboxesTable) === []) {
            return false;
        }
        $quotedMbx = SqlIdentifierValidator::quote($mailboxesTable);
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM {$quotedMbx} WHERE `mail_server_id` = :id");
        $stmt->execute([':id' => $recordId]);

        return (int) $stmt->fetchColumn() > 0;
    }

    private function resolveCodeCollision(string $quotedTbl, int $recordId, string $code): void
    {
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$quotedTbl} WHERE `code` = :code AND `id` <> :id LIMIT 1");
        $stmt->execute([':code' => $code, ':id' => $recordId]);
        $conflictId = $stmt->fetchColumn();
        if ($conflictId !== false) {
            $renamed = mb_substr($code . '_legacy_' . (int) $conflictId, 0, 64);
            $upd = $this->pdo->prepare("UPDATE {$quotedTbl} SET `code` = :new_code WHERE `id` = :cid");
            $upd->execute([':new_code' => $renamed, ':cid' => (int) $conflictId]);
        }
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, int|string|null>
     */
    private function buildNormalizedParams(
        AppTier $targetTier,
        int $recordId,
        string $code,
        array $r,
        bool $hasPwdCols,
    ): array {
        $rawSieveHost = isset($r['sieve_host']) && is_string($r['sieve_host']) ? trim($r['sieve_host']) : '';
        $oauthId = $this->resolveTargetOauthIntegrationId($targetTier, $r['oauth_integration_id'] ?? null);

        $params = [
            ':id'                => $recordId,
            ':name'              => mb_substr(trim((string) ($r['name'] ?? $code)), 0, 128),
            ':code'              => $code,
            ':imap_host'         => mb_substr(trim((string) ($r['imap_host'] ?? '')), 0, 255),
            ':imap_port'         => max(1, min(65535, (int) ($r['imap_port'] ?? 993))),
            ':imap_encryption'   => mb_substr(trim((string) ($r['imap_encryption'] ?? 'ssl')), 0, 32),
            ':smtp_host'         => mb_substr(trim((string) ($r['smtp_host'] ?? '')), 0, 255),
            ':smtp_port'         => max(1, min(65535, (int) ($r['smtp_port'] ?? 465))),
            ':smtp_encryption'   => mb_substr(trim((string) ($r['smtp_encryption'] ?? 'ssl')), 0, 32),
            ':sieve_enabled'     => (int) !empty($r['sieve_enabled']),
            ':sieve_host'        => $rawSieveHost !== '' ? mb_substr($rawSieveHost, 0, 255) : null,
            ':sieve_port'        => max(1, min(65535, (int) ($r['sieve_port'] ?? 4190))),
            ':sieve_encryption'  => mb_substr(trim((string) ($r['sieve_encryption'] ?? 'starttls')), 0, 32),
            ':oauth_id'          => $oauthId,
            ':require_tls'       => isset($r['require_tls']) ? (int) (bool) $r['require_tls'] : 1,
            ':allow_self_signed' => (int) !empty($r['allow_self_signed']),
            ':is_public'         => isset($r['is_public_for_users']) ? (int) (bool) $r['is_public_for_users'] : 1,
            ':is_default'        => (int) !empty($r['is_default']),
            ':spf_status'        => mb_substr(trim((string) ($r['spf_status'] ?? 'valid')), 0, 32),
            ':dkim_status'       => mb_substr(trim((string) ($r['dkim_status'] ?? 'valid')), 0, 32),
            ':dmarc_status'      => mb_substr(trim((string) ($r['dmarc_status'] ?? 'valid')), 0, 32),
            ':description'       => isset($r['description']) && is_string($r['description']) ? $r['description'] : null,
            ':is_active'         => isset($r['is_active']) ? (int) (bool) $r['is_active'] : 1,
            ':status'            => mb_substr(trim((string) ($r['status'] ?? 'active')), 0, 32),
            ':special_access'    => max(0, min(3, (int) ($r['special_access'] ?? 1))),
        ];

        if ($hasPwdCols) {
            $rawPasswordId = $r['password_integration_id'] ?? null;
            $params[':password_id'] = $this->resolveTargetOauthIntegrationId($targetTier, $rawPasswordId);
            $params[':password_enabled'] = (int) (!empty($r['password_change_enabled'])
                || $this->hasActivePanelPasswordIntegration($rawPasswordId));
        }

        return $params;
    }

    /** @param array<int|string, mixed> $tableCols */
    private function hasColumn(array $tableCols, string $column): bool
    {
        return isset($tableCols[$column]) || in_array($column, $tableCols, true);
    }

    private function resolveTargetOauthIntegrationId(AppTier $targetTier, mixed $rawOauthId): ?int
    {
        $oauthId = is_numeric($rawOauthId) ? (int) $rawOauthId : 0;
        $integrationsTable = $targetTier->moduleTable('integrations');
        if ($oauthId <= 0 || SqlTableSchemaHelper::getTableColumns($this->pdo, $integrationsTable) === []) {
            return null;
        }
        $quotedTbl = SqlIdentifierValidator::quote($integrationsTable);
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$quotedTbl} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $oauthId]);

        return $stmt->fetchColumn() !== false ? $oauthId : null;
    }

    private function hasActivePanelPasswordIntegration(mixed $rawIntegrationId): bool
    {
        $integrationId = is_numeric($rawIntegrationId) ? (int) $rawIntegrationId : 0;
        $panelIntegrations = AppTier::from('panel')->moduleTable('integrations');
        if ($integrationId <= 0 || SqlTableSchemaHelper::getTableColumns($this->pdo, $panelIntegrations) === []) {
            return false;
        }
        $quotedTbl = SqlIdentifierValidator::quote($panelIntegrations);
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM {$quotedTbl} WHERE `id` = :id AND `status` = 'active' AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':id' => $integrationId]);

        return $stmt->fetchColumn() !== false;
    }
}
