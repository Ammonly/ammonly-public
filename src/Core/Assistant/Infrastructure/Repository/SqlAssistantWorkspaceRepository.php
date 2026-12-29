<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Domain\Repository\AssistantWorkspaceRepositoryInterface;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Password\PasswordTimingEqualizer;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfileActionPermissionRepository;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use Exception;
use PDO;
use PDOException;

/**
 * SQL persistence adapter for AI Copilot picklists, field similarity preflights,
 * fallback quota queries, and transactional system AI user provisioning.
 */
final readonly class SqlAssistantWorkspaceRepository implements AssistantWorkspaceRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function hasPicklistCatalog(string $prefix): bool
    {
        return SqlTableSchemaHelper::hasColumn($this->pdo, $prefix . 'core_picklist_records', 'name');
    }

    public function listPicklists(string $prefix, int $limit = 300): array
    {
        $pkTable = $prefix . 'core_picklist_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $pkTable, 'name')) {
            return [];
        }
        $quoted = SqlIdentifierValidator::quote($pkTable);
        $bounded = max(1, $limit);
        $stmt = $this->pdo->query(
            "SELECT `id`, `name`, `label`, `is_system` FROM {$quoted} ORDER BY `id` ASC LIMIT {$bounded}"
        );

        /** @var list<array<string, mixed>> */
        return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    public function listPicklistValues(string $prefix, int $picklistId, int $limit = 120): array
    {
        $valTable = $prefix . 'core_picklist_value_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $valTable);
        if (!isset($cols['picklist_id'], $cols['value'], $cols['label'])) {
            return [];
        }
        $quoted = SqlIdentifierValidator::quote($valTable);
        $order = isset($cols['sort_order']) ? '`sort_order` ASC, `id` ASC' : '`id` ASC';
        $bounded = max(1, $limit);
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `value`, `label`, `color`, `icon_class`, `is_default`, `is_active` "
            . "FROM {$quoted} WHERE `picklist_id` = :pid ORDER BY {$order} LIMIT {$bounded}"
        );
        $stmt->bindValue(':pid', $picklistId, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listModuleFieldsForSimilarity(string $prefix, int $moduleId = 0, int $limit = 150): array
    {
        $fldTable = $prefix . 'core_field_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $fldTable, 'field_key')) {
            return [];
        }
        $quoted = SqlIdentifierValidator::quote($fldTable);
        $bounded = max(1, $limit);
        $sql = $moduleId > 0
            ? "SELECT `field_key`, `label`, `uitype_id` FROM {$quoted} WHERE `module_id` = :mid LIMIT {$bounded}"
            : "SELECT `field_key`, `label`, `uitype_id` FROM {$quoted} LIMIT {$bounded}";
        $stmt = $this->pdo->prepare($sql);
        if ($moduleId > 0) {
            $stmt->bindValue(':mid', $moduleId, PDO::PARAM_INT);
        }
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function countRecentChatLogs(AppTier $tier, string $column, int $id, int $windowSeconds): int
    {
        $table = $tier->logsTable('ai_chat');
        $eligible = in_array($column, ['human_user_id', 'integration_id'], true)
            && SqlTableSchemaHelper::hasColumn($this->pdo, $table, $column);
        if (!$eligible) {
            return 0;
        }
        try {
            $quoted = SqlIdentifierValidator::quote($table);
            $col = SqlIdentifierValidator::quote($column);
            $since = gmdate('Y-m-d H:i:s', time() - $windowSeconds);
            $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM {$quoted} WHERE {$col} = :id AND `created_at` >= :since");
            $stmt->execute([':id' => $id, ':since' => $since]);

            return (int) $stmt->fetchColumn();
        } catch (PDOException $e) {
            error_log('[SqlAssistantWorkspaceRepository] countRecentChatLogs failed: ' . $e->getMessage());

            return 0;
        }
    }

    public function sumRecentChatTokens(AppTier $tier, int $integrationId, int $windowSeconds): int
    {
        $table = $tier->logsTable('ai_chat');
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'total_tokens')) {
            return 0;
        }
        try {
            $quoted = SqlIdentifierValidator::quote($table);
            $since = gmdate('Y-m-d H:i:s', time() - $windowSeconds);
            $stmt = $this->pdo->prepare(
                "SELECT COALESCE(SUM(`total_tokens`), 0) FROM {$quoted} "
                . 'WHERE `integration_id` = :id AND `created_at` >= :since'
            );
            $stmt->execute([':id' => $integrationId, ':since' => $since]);

            return (int) $stmt->fetchColumn();
        } catch (PDOException $e) {
            error_log('[SqlAssistantWorkspaceRepository] sumRecentChatTokens failed: ' . $e->getMessage());

            return 0;
        }
    }

    public function findAiLlmIntegration(AppTier $tier, int $integrationId): ?array
    {
        $quotedInteg = SqlIdentifierValidator::quote($tier->prefix() . 'mod_integrations_records');
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `name`, `category`, `ai_user_id` FROM {$quotedInteg} "
            . 'WHERE `id` = :id AND `special_access` != 3 LIMIT 1'
        );
        $stmt->execute([':id' => $integrationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return (is_array($row) && (string) ($row['category'] ?? '') === 'ai_llm') ? $row : null;
    }

    public function provisionAndLinkAiUser(
        AppTier $tier,
        int $integrationId,
        int $existingUserId,
        int $actorUserId,
        array $normalizedFields,
        bool $enableChatOnProfile,
    ): int {
        $quotedInteg = SqlIdentifierValidator::quote($tier->prefix() . 'mod_integrations_records');
        $usersTable = $tier->usersTable();
        $quotedUsers = SqlIdentifierValidator::quote($usersTable);

        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $aiUserId = $existingUserId > 0
                ? $this->updateExistingAiUser(
                    $usersTable,
                    $quotedUsers,
                    $existingUserId,
                    $integrationId,
                    $normalizedFields
                )
                : $this->insertNewAiUser($usersTable, $quotedUsers, $integrationId, $actorUserId, $normalizedFields);

            $this->pdo->prepare("UPDATE {$quotedInteg} SET `ai_user_id` = :uid WHERE `id` = :id")
                ->execute([':uid' => $aiUserId, ':id' => $integrationId]);

            if ($enableChatOnProfile) {
                (new SqlProfileActionPermissionRepository($this->pdo, $tier->prefix()))
                    ->setActionPermission((int) $normalizedFields['profile_id'], 'ai_chat', null, true);
            }
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
            SqlUserRepository::clearCache();

            return $aiUserId;
        } catch (Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @param array<string, mixed> $fields */
    private function insertNewAiUser(
        string $usersTable,
        string $quotedUsers,
        int $integrationId,
        int $actorUserId,
        array $fields,
    ): int {
        $available = SqlTableSchemaHelper::getTableColumns($this->pdo, $usersTable);
        $candidates = [
            'username'            => $fields['username'],
            'email'               => $fields['email'],
            'password_hash'       => PasswordTimingEqualizer::hashRandomUnusable(),
            'first_name'          => $fields['first_name'],
            'last_name'           => $fields['last_name'],
            'status'              => 'active',
            'is_active'           => 1,
            'special_access'      => 1,
            'profile_id'          => $fields['profile_id'],
            'access_id'           => $fields['access_id'],
            'structure_id'        => $fields['structure'],
            'company_id'          => $fields['company_id'],
            'is_superuser'        => 0,
            'auth_mode'           => 'local_only',
            'is_ai_agent'         => 1,
            'ai_integration_id'   => $integrationId,
            'ai_visibility_scope' => $fields['visibility'],
            'created_by'          => max(1, $actorUserId),
            'owner'               => max(1, $actorUserId),
        ];

        $cols = [];
        $placeholders = [];
        $params = [];
        foreach ($candidates as $col => $val) {
            if (($val === null && in_array($col, ['structure_id', 'company_id'], true)) || !isset($available[$col])) {
                continue;
            }
            $cols[] = SqlIdentifierValidator::quote($col);
            $placeholders[] = ':' . $col;
            $params[':' . $col] = $val;
        }

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $quotedUsers,
            implode(', ', $cols),
            implode(', ', $placeholders)
        );
        $this->pdo->prepare($sql)->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string, mixed> $fields */
    private function updateExistingAiUser(
        string $usersTable,
        string $quotedUsers,
        int $userId,
        int $integrationId,
        array $fields,
    ): int {
        $available = SqlTableSchemaHelper::getTableColumns($this->pdo, $usersTable);
        $updates = [
            'username'            => $fields['username'],
            'first_name'          => $fields['first_name'],
            'last_name'           => $fields['last_name'],
            'profile_id'          => $fields['profile_id'],
            'access_id'           => $fields['access_id'],
            'structure_id'        => $fields['structure'],
            'company_id'          => $fields['company_id'],
            'is_superuser'        => 0,
            'status'              => 'active',
            'special_access'      => 1,
            'is_ai_agent'         => 1,
            'ai_integration_id'   => $integrationId,
            'ai_visibility_scope' => $fields['visibility'],
        ];

        $sets = [];
        $params = [':id' => $userId];
        foreach ($updates as $col => $val) {
            if (isset($available[$col])) {
                $sets[] = SqlIdentifierValidator::quote($col) . ' = :' . $col;
                $params[':' . $col] = $val;
            }
        }
        $this->pdo->prepare("UPDATE {$quotedUsers} SET " . implode(', ', $sets) . ' WHERE `id` = :id')
            ->execute($params);

        return $userId;
    }
}
