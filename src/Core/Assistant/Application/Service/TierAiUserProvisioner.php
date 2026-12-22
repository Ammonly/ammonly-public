<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Security\Password\PasswordTimingEqualizer;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Profiles\Infrastructure\Repository\SqlProfileActionPermissionRepository;
use App\Modules\User\Infrastructure\Repository\SqlUserRepository;
use Exception;
use PDO;

/**
 * Provisions and links non-interactive system AI users (`is_ai_agent = 1`) inside `$currentTier->usersTable()`.
 *
 * @package App\Core\Assistant\Application\Service
 */
final readonly class TierAiUserProvisioner
{
    public const string AI_EMAIL_DOMAIN = 'ai.internal.invalid';

    public function __construct(
        private PDO $pdo,
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    /**
     * @param array<string, mixed> $spec
     * @return array{ai_user_id: int, username: string, email: string, visibility_scope: string}
     */
    public function provisionLinkedAiUser(
        AppTier $currentTier,
        int $integrationId,
        array $spec,
        int $actorUserId,
        ?PermissionContext $actorContext = null,
    ): array {
        $quotedInteg = SqlIdentifierValidator::quote($currentTier->prefix() . 'mod_integrations_records');
        $usersTable = $currentTier->usersTable();
        $quotedUsers = SqlIdentifierValidator::quote($usersTable);

        $integRow = $this->fetchAiIntegrationRow($quotedInteg, $integrationId);
        if ($integRow === null) {
            throw new AiCopilotException('Target AI LLM integration was not found on this tier.', 'ai_not_found', 404);
        }

        $username = $this->sanitizeUsername((string) ($spec['username'] ?? ''));
        $profileId = max(1, (int) ($spec['profile_id'] ?? 1));
        $visibility = $this->resolveVisibilityScope($currentTier, $spec);
        $email = sprintf('%s.t%d.i%d@%s', $username, $currentTier->tierId(), $integrationId, self::AI_EMAIL_DOMAIN);
        $normalized = $this->buildNormalizedUserFields($spec, $integRow, $username, $email, $profileId, $visibility);
        $this->assertActorPrivilegeCeiling(
            $currentTier,
            $actorContext,
            $profileId,
            (int) $normalized['access_id'],
            !empty($spec['enable_chat_on_profile'])
        );

        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $existingUserId = isset($integRow['ai_user_id']) ? (int) $integRow['ai_user_id'] : 0;
            $aiUserId = $existingUserId > 0
                ? $this->updateExistingAiUser($usersTable, $quotedUsers, $existingUserId, $integrationId, $normalized)
                : $this->insertNewAiUser($usersTable, $quotedUsers, $integrationId, $actorUserId, $normalized);

            $this->pdo->prepare("UPDATE {$quotedInteg} SET `ai_user_id` = :uid WHERE `id` = :id")
                ->execute([':uid' => $aiUserId, ':id' => $integrationId]);

            if (!empty($spec['enable_chat_on_profile'])) {
                $this->grantAiChatOnProfile($currentTier, $profileId);
            }
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
            SqlUserRepository::clearCache();

            return [
                'ai_user_id'       => $aiUserId,
                'username'         => $username,
                'email'            => $email,
                'visibility_scope' => $visibility,
            ];
        } catch (Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($e instanceof AiCopilotException) {
                throw $e;
            }
            throw new AiCopilotException(
                'Failed to provision AI system user: ' . $e->getMessage(),
                'ai_user_error',
                422
            );
        }
    }

    /** @param array<string, mixed> $spec */
    private function resolveVisibilityScope(AppTier $currentTier, array $spec): string
    {
        $raw = (string) ($spec['visibility_scope'] ?? '');
        if (in_array($raw, ['follow_acl', 'tier_authenticated'], true)) {
            return $raw;
        }

        return $currentTier->isStorefront() ? 'tier_authenticated' : 'follow_acl';
    }

    /**
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $integRow
     * @return array<string, mixed>
     */
    private function buildNormalizedUserFields(
        array $spec,
        array $integRow,
        string $username,
        string $email,
        int $profileId,
        string $visibility,
    ): array {
        $defaultLast = (string) ($integRow['name'] ?? 'Copilot');
        $rawAccess = isset($spec['access_id']) ? (int) $spec['access_id'] : 0;

        return [
            'username'   => $username,
            'email'      => $email,
            'first_name' => trim((string) ($spec['first_name'] ?? 'AI')) ?: 'AI',
            'last_name'  => trim((string) ($spec['last_name'] ?? $defaultLast)) ?: 'Copilot',
            'profile_id' => $profileId,
            'access_id'  => $rawAccess > 0 ? $rawAccess : 1,
            'structure'  => self::positiveIntOrNull($spec['structure_id'] ?? null),
            'company_id' => self::positiveIntOrNull($spec['company_id'] ?? null),
            'visibility' => $visibility,
        ];
    }

    private static function positiveIntOrNull(mixed $val): ?int
    {
        return is_numeric($val) && (int) $val > 0 ? (int) $val : null;
    }

    /** @return array<string, mixed>|null */
    private function fetchAiIntegrationRow(string $quotedInteg, int $integrationId): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `name`, `category`, `ai_user_id` FROM {$quotedInteg} "
            . 'WHERE `id` = :id AND `special_access` != 3 LIMIT 1'
        );
        $stmt->execute([':id' => $integrationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return (is_array($row) && (string) ($row['category'] ?? '') === 'ai_llm') ? $row : null;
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

    private function grantAiChatOnProfile(AppTier $currentTier, int $profileId): void
    {
        (new SqlProfileActionPermissionRepository($this->pdo, $currentTier->prefix()))
            ->setActionPermission($profileId, 'ai_chat', null, true);
    }

    private function assertActorPrivilegeCeiling(
        AppTier $currentTier,
        ?PermissionContext $actorContext,
        int $profileId,
        int $accessId,
        bool $enableChatOnProfile,
    ): void {
        if ($actorContext === null) {
            return;
        }
        if ($this->permissionGuard === null) {
            throw new AiCopilotException(
                'Forbidden: Missing authorization guard for AI user provisioning.',
                'ai_privilege_ceiling',
                403
            );
        }
        try {
            $this->permissionGuard->assertDelegatedIdentityCeiling(
                'integrations',
                $actorContext,
                $currentTier->tierId(),
                $profileId,
                $accessId,
                [],
                $enableChatOnProfile
            );
        } catch (PermissionDeniedException) {
            throw new AiCopilotException(
                'Forbidden: Requested AI user profile or access rule exceeds actor privilege ceiling.',
                'ai_privilege_ceiling',
                403
            );
        }
    }

    private function sanitizeUsername(string $raw): string
    {
        $clean = preg_replace('/[^\w.\-]/', '_', strtolower(trim($raw))) ?? '';
        $clean = trim($clean, '._-');
        if ($clean === '' || $clean === 'system') {
            $clean = 'ai_copilot_' . substr(bin2hex(random_bytes(3)), 0, 6);
        }

        return substr($clean, 0, 44);
    }
}
