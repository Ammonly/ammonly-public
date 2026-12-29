<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Dav\Domain\Repository\DavAccountAndQueueRepositoryInterface;
use Exception;
use PDO;
use PDOException;

/**
 * SQL implementation for DAV integration lookup, per-user DAV principals, and queue job persistence.
 */
final readonly class SqlDavAccountAndQueueRepository implements DavAccountAndQueueRepositoryInterface
{
    private const array SUPPORTED_OWNER_MODULES = ['calendar', 'contacts', 'tickets'];

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    public function findActiveIntegrationApiUrl(string $driver): string
    {
        $integTable = $this->tablePrefix . 'mod_integrations_records';
        if (
            !SqlIdentifierValidator::isValid($integTable)
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $integTable, 'driver')
        ) {
            return '';
        }

        try {
            $quoted = SqlIdentifierValidator::quote($integTable);
            $sql = "SELECT `api_url` FROM {$quoted} "
                . "WHERE `driver` = :driver AND `status` = 'active' AND `special_access` = 1 "
                . 'ORDER BY `id` ASC LIMIT 1';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':driver' => $driver]);
            $url = $stmt->fetchColumn();

            return is_string($url) ? trim($url) : '';
        } catch (Exception) {
            return '';
        }
    }

    public function listActiveDavUserRows(): array
    {
        $rawTable = $this->tablePrefix . 'mod_users_records';
        if (!SqlIdentifierValidator::isValid($rawTable)) {
            return [];
        }
        $table = SqlIdentifierValidator::quote($rawTable);
        $aiFilter = SqlTableSchemaHelper::hasColumn($this->pdo, $rawTable, 'is_ai_agent')
            ? ' AND `is_ai_agent` = 0'
            : '';
        $sql = "SELECT `id`, `dav_account` FROM {$table} "
            . "WHERE `status` = 'active' AND `special_access` = 1 AND `has_dav_account` = 1{$aiFilter}";

        $result = [];
        try {
            $stmt = $this->pdo->query($sql);
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            foreach ($rows as $row) {
                $result[] = [
                    'id' => (int) ($row['id'] ?? 0),
                    'dav_account' => trim((string) ($row['dav_account'] ?? '')),
                ];
            }
        } catch (Exception $e) {
            error_log('[SqlDavAccountAndQueueRepository] listActiveDavUserRows failed: ' . $e->getMessage());
        }

        return $result;
    }

    public function findExplicitUserDavAccount(int $userId): ?string
    {
        $table = $this->tablePrefix . 'mod_users_records';
        if (!SqlIdentifierValidator::isValid($table)) {
            return null;
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $accessSql = SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'special_access')
            ? ' AND `special_access` = 1'
            : '';
        $statusSql = SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'status')
            ? " AND `status` = 'active'"
            : '';
        $aiSql = SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'is_ai_agent')
            ? ' AND `is_ai_agent` = 0'
            : '';
        $sql = "SELECT `id`, `dav_account`, `has_dav_account` FROM {$quotedTable} "
            . "WHERE `id` = :id{$accessSql}{$statusSql}{$aiSql} LIMIT 1";

        $account = null;
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row) && ((int) ($row['has_dav_account'] ?? 0)) === 1) {
                $account = trim((string) ($row['dav_account'] ?? ''));
            }
        } catch (Exception $e) {
            error_log('[SqlDavAccountAndQueueRepository] findExplicitUserDavAccount failed: ' . $e->getMessage());
        }

        return $account;
    }

    public function findOwnedMailboxCipherLookup(int $userId, string $explicitDavAccount): array
    {
        $mailboxTable = $this->tablePrefix . 'mod_user_mailboxes_records';
        if (
            !SqlIdentifierValidator::isValid($mailboxTable)
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $mailboxTable, 'owner')
        ) {
            return ['has_mailbox_schema' => false, 'row' => null];
        }

        $matchedRow = null;
        try {
            $quoted = SqlIdentifierValidator::quote($mailboxTable);
            $params = [':uid' => $userId];
            $accountFilter = '';
            if ($explicitDavAccount !== '') {
                $accountFilter = ' AND `email` = :dav_email';
                $params[':dav_email'] = $explicitDavAccount;
            }
            $sql = "SELECT `id`, `email`, `password` FROM {$quoted} "
                . "WHERE `owner` = :uid AND `status` = 'active' AND `special_access` = 1{$accountFilter} "
                . 'ORDER BY `id` ASC LIMIT 1';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $matchedRow = [
                    'id' => (int) ($row['id'] ?? 0),
                    'email' => trim((string) ($row['email'] ?? '')),
                    'password' => (string) ($row['password'] ?? ''),
                ];
            }
        } catch (Exception) {
            $matchedRow = null;
        }

        return ['has_mailbox_schema' => true, 'row' => $matchedRow];
    }

    public function resolveActiveRecordOwnerId(string $moduleName, int $recordId): int
    {
        $table = $this->tablePrefix . 'mod_' . $moduleName . '_records';
        if (
            $recordId <= 0
            || !in_array($moduleName, self::SUPPORTED_OWNER_MODULES, true)
            || !SqlIdentifierValidator::isValid($table)
        ) {
            return 0;
        }

        $ownerId = 0;
        try {
            $quoted = SqlIdentifierValidator::quote($table);
            $stmt = $this->pdo->prepare(
                "SELECT `owner` FROM {$quoted} WHERE `id` = :id AND `special_access` = 1 LIMIT 1"
            );
            $stmt->execute([':id' => $recordId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $ownerId = is_array($row) ? max(0, (int) ($row['owner'] ?? 0)) : 0;
        } catch (PDOException) {
            $ownerId = 0;
        }

        return $ownerId;
    }

    public function enqueuePushJob(string $jobType, string $label, string $payloadJson, int $actorUserId): int
    {
        $table = $this->tablePrefix . 'mod_queue_records';
        $quoted = SqlIdentifierValidator::quote($table);
        $effectiveUserId = $actorUserId > 0 ? $actorUserId : 1;
        $sql = "INSERT INTO {$quoted} (`job_type`, `label`, `status`, `payload`, `total_items`, `created_by`, `owner`)"
            . " VALUES (:job_type, :label, 'pending', :payload, 1, :created_by, :owner)";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':job_type' => $jobType,
            ':label' => $label,
            ':payload' => $payloadJson,
            ':created_by' => $effectiveUserId,
            ':owner' => $effectiveUserId,
        ]);

        return (int) $this->pdo->lastInsertId();
    }
}
