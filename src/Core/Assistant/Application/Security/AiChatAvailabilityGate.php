<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Application\Service\AiRuntimeLimitsConfig;
use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Assistant\Domain\Model\AiHardPolicy;
use App\Core\Assistant\Domain\Model\AiIntegrationConfig;
use App\Core\Assistant\Domain\Model\AvailableAiAssistantDto;
use App\Core\Assistant\Infrastructure\Repository\SqlAiIntegrationRepository;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Enforces the 3-Condition Authenticated Availability Gate (`a AND b AND c`) on `$currentTier`:
 * - Authenticated user only (`401` for guests across all tiers including `shop`);
 * - `(a)` Active AI LLM integration exists on `$currentTier` linked to an active AI system user;
 * - `(b)` Logged-in human user is permitted to see that AI system user (`follow_acl` or `tier_authenticated`);
 * - `(c)` Logged-in human user holds the `ai_chat` capability on their Profile/Access (`canTool`).
 *
 * @package App\Core\Assistant\Application\Security
 */
final readonly class AiChatAvailabilityGate
{
    public function __construct(
        private PDO $pdo,
        private SqlAiIntegrationRepository $integrationRepo,
        private PermissionGuard $permissionGuard,
        private AiRuntimeLimitsConfig $limitsConfig = new AiRuntimeLimitsConfig(),
    ) {
    }

    /**
     * Lists all AI assistants visible and usable by `$humanContext` on `$currentTier`.
     *
     * @return list<AvailableAiAssistantDto>
     */
    public function listAvailableAssistants(AppTier $currentTier, PermissionContext $humanContext): array
    {
        if (!$this->isHumanEligibleForTierChat($currentTier, $humanContext)) {
            return [];
        }

        $activeIntegrations = $this->integrationRepo->findActiveForTier($currentTier);
        $aiUsersById = $this->fetchActiveAiUsers($currentTier, $this->collectLinkedUserIds($activeIntegrations));
        if ($aiUsersById === []) {
            return [];
        }

        return $this->hydrateVisibleAssistants($currentTier, $humanContext, $activeIntegrations, $aiUsersById);
    }

    private function isHumanEligibleForTierChat(AppTier $currentTier, PermissionContext $humanContext): bool
    {
        return $humanContext->isAuthenticated()
            && $this->limitsConfig->isChatEnabled($currentTier)
            && $this->permissionGuard->canTool($humanContext, 'ai_chat');
    }

    /**
     * @param list<AiIntegrationConfig> $activeIntegrations
     * @return list<int>
     */
    private function collectLinkedUserIds(array $activeIntegrations): array
    {
        $ids = [];
        foreach ($activeIntegrations as $cfg) {
            if ($cfg->aiUserId !== null && $cfg->aiUserId > 0) {
                $ids[] = $cfg->aiUserId;
            }
        }

        return $ids;
    }

    /**
     * @param list<AiIntegrationConfig>          $activeIntegrations
     * @param array<int, array<string, mixed>>   $aiUsersById
     * @return list<AvailableAiAssistantDto>
     */
    private function hydrateVisibleAssistants(
        AppTier $currentTier,
        PermissionContext $humanContext,
        array $activeIntegrations,
        array $aiUsersById,
    ): array {
        $usersModuleMeta = $this->buildUsersModuleMetadata($currentTier);
        $available = [];
        foreach ($activeIntegrations as $cfg) {
            $aiRow = $cfg->aiUserId !== null ? ($aiUsersById[$cfg->aiUserId] ?? null) : null;
            if ($aiRow === null || !$this->canHumanSeeAiUser($humanContext, $usersModuleMeta, $aiRow)) {
                continue;
            }
            $policy = AiHardPolicy::fromJson($cfg->rawHardPolicyJson, $currentTier);
            $fullName = trim(((string) ($aiRow['first_name'] ?? '')) . ' ' . ((string) ($aiRow['last_name'] ?? '')));
            $rawAvatar = $aiRow['avatar_url'] ?? null;
            $available[] = new AvailableAiAssistantDto(
                aiUserId: (int) $aiRow['id'],
                username: (string) $aiRow['username'],
                displayName: $fullName !== '' ? $fullName : (string) $aiRow['username'],
                avatarUrl: is_string($rawAvatar) && $rawAvatar !== '' ? $rawAvatar : null,
                integrationId: $cfg->id,
                integrationName: $cfg->name,
                driver: $cfg->driver,
                modelIdentifier: $cfg->effectiveModel(),
                confirmationMode: $policy->confirmationMode
            );
        }

        return $available;
    }

    /**
     * Resolves a specific authorized AI assistant + integration pair or throws `AiCopilotException`.
     *
     * @return array{0: AvailableAiAssistantDto, 1: AiIntegrationConfig}
     */
    public function assertAssistantAuthorized(
        AppTier $currentTier,
        PermissionContext $humanContext,
        ?int $requestedAiUserId = null,
    ): array {
        if (!$humanContext->isAuthenticated()) {
            throw AiCopilotException::unauthenticated();
        }
        $assistants = $this->listAvailableAssistants($currentTier, $humanContext);
        if ($assistants === []) {
            throw AiCopilotException::unavailable();
        }

        $chosen = null;
        if ($requestedAiUserId === null || $requestedAiUserId <= 0) {
            $chosen = $assistants[0];
        } else {
            foreach ($assistants as $candidate) {
                if ($candidate->aiUserId === $requestedAiUserId) {
                    $chosen = $candidate;
                    break;
                }
            }
        }
        if ($chosen === null) {
            throw AiCopilotException::unavailable('Selected AI assistant is not visible or active for your account.');
        }

        $config = $this->integrationRepo->findById($currentTier, $chosen->integrationId);
        if ($config === null || !$config->isActiveAndLinked()) {
            throw AiCopilotException::unavailable();
        }

        return [$chosen, $config];
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    private function fetchActiveAiUsers(AppTier $tier, array $ids): array
    {
        $uniqueIds = array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
        if ($uniqueIds === []) {
            return [];
        }

        $table = $tier->usersTable();
        $schemaCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if ($schemaCols === [] || !isset($schemaCols['is_ai_agent'])) {
            return [];
        }

        $wanted = [
            'id', 'username', 'first_name', 'last_name', 'avatar_url', 'status', 'is_active',
            'special_access', 'is_ai_agent', 'ai_visibility_scope', 'company_id',
            'owner', 'co_owners', 'shared_with', 'is_shared', 'is_superuser',
        ];
        $select = [];
        foreach ($wanted as $col) {
            if (isset($schemaCols[$col])) {
                $select[] = SqlIdentifierValidator::quote($col);
            }
        }

        $placeholders = implode(',', array_fill(0, count($uniqueIds), '?'));
        $quoted = SqlIdentifierValidator::quote($table);
        $extraWhere = isset($schemaCols['is_active']) ? ' AND `is_active` = 1' : '';
        $statusWhere = isset($schemaCols['status']) ? " AND `status` = 'active'" : '';
        $sql = sprintf(
            'SELECT %s FROM %s WHERE `id` IN (%s) AND `is_ai_agent` = 1 AND `special_access` = 1%s%s',
            implode(', ', $select),
            $quoted,
            $placeholders,
            $statusWhere,
            $extraWhere
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($uniqueIds);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $byId = [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['id'])) {
                $byId[(int) $row['id']] = $row;
            }
        }

        return $byId;
    }

    /** @param array<string, mixed> $aiRow */
    private function canHumanSeeAiUser(
        PermissionContext $humanContext,
        ModuleMetadata $usersMeta,
        array $aiRow,
    ): bool {
        $botCompanyId = isset($aiRow['company_id']) && is_numeric($aiRow['company_id'])
            ? (int) $aiRow['company_id']
            : 0;
        if (
            $botCompanyId > 0
            && $humanContext->actorCompanyId !== null
            && $humanContext->actorCompanyId > 0
            && $botCompanyId !== $humanContext->actorCompanyId
        ) {
            return false;
        }

        $scope = (string) ($aiRow['ai_visibility_scope'] ?? 'follow_acl');
        if ($scope === 'tier_authenticated') {
            return true;
        }

        return $this->permissionGuard->canReadModule($usersMeta, $humanContext)
            && $this->permissionGuard->canRecord(
                $humanContext,
                $aiRow + ['module_name' => $usersMeta->name],
                'read'
            );
    }

    private function buildUsersModuleMetadata(AppTier $tier): ModuleMetadata
    {
        return new ModuleMetadata(
            id: 0,
            type: 'crud',
            name: $tier->usersModuleName(),
            label: 'Users',
            routeUrl: '/users',
            apiEndpoint: '/api/v1/records/users',
            iconClass: 'bi bi-people',
            version: '1.0.0',
            isActive: true,
            description: 'Users',
            tableName: $tier->usersTable(),
            tableAlias: 'u',
            primaryKey: 'id',
            tier: $tier->value
        );
    }
}
