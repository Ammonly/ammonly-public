<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Application\DTO\AiSchemaUpdateDto;
use App\Core\Assistant\Application\DTO\AiUserProvisionDto;
use App\Core\Assistant\Application\Schema\DefaultAiSchemaFactory;
use App\Core\Assistant\Application\Schema\TierAiContextCompiler;
use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Assistant\Domain\Model\AiHardPolicy;
use App\Core\Assistant\Domain\Model\AiIntegrationConfig;
use App\Core\Assistant\Infrastructure\Repository\SqlAiChatAuditLogger;
use App\Core\Assistant\Infrastructure\Repository\SqlAiIntegrationRepository;
use App\Core\Assistant\Infrastructure\Repository\SqlAiThreadAndProposalRepository;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Application service encapsulating AI Integration diagnostics, model discovery, AI User provisioning,
 * AI Schema inspection/editing, user thread history, and audit log payload retrieval.
 *
 * Keeps Presentation controllers 100% isolated from `PDO` and `Sql*Repository` implementations.
 *
 * @package App\Core\Assistant\Application\Service
 */
final readonly class AiAdminManagementService
{
    public function __construct(
        private SqlAiIntegrationRepository $integrationRepo,
        private SqlAiThreadAndProposalRepository $threadRepo,
        private SqlAiChatAuditLogger $auditLogger,
        private LlmGatewayService $llmGateway,
        private TierAiUserProvisioner $userProvisioner,
        private TierAiContextCompiler $contextCompiler,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listUserThreads(AppTier $tier, int $humanUserId, ?int $aiUserId = null): array
    {
        return $this->threadRepo->listThreadsForUser($tier, $humanUserId, $aiUserId);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getUserThread(AppTier $tier, string $threadUuid, int $humanUserId): ?array
    {
        $row = $this->threadRepo->findThreadForUser($tier, $threadUuid, $humanUserId);
        if ($row === null) {
            return null;
        }
        $turns = json_decode((string) ($row['turns_json'] ?? '[]'), true);
        $row['turns'] = is_array($turns) ? $turns : [];
        unset($row['turns_json']);

        return $row;
    }

    public function archiveUserThread(AppTier $tier, string $threadUuid, int $humanUserId): bool
    {
        return $this->threadRepo->archiveThreadForUser($tier, $threadUuid, $humanUserId);
    }

    /**
     * @return array{ok: bool, models: list<string>, latency_ms: int, message: string}
     */
    public function testIntegration(AppTier $tier, int $integrationId): array
    {
        return $this->llmGateway->testConnection($this->requireIntegration($tier, $integrationId));
    }

    /**
     * @return list<string>
     */
    public function discoverModels(AppTier $tier, int $integrationId): array
    {
        return $this->llmGateway->discoverModels($this->requireIntegration($tier, $integrationId));
    }

    /**
     * @return array{ai_user_id: int, username: string, email: string, visibility_scope: string}
     */
    public function provisionAiUser(
        AppTier $tier,
        int $integrationId,
        AiUserProvisionDto $dto,
        int $actorUserId,
        ?PermissionContext $actorContext = null,
    ): array {
        return $this->userProvisioner->provisionLinkedAiUser($tier, $integrationId, [
            'username'               => $dto->username,
            'first_name'             => $dto->firstName,
            'last_name'              => $dto->lastName,
            'profile_id'             => $dto->profileId,
            'access_id'              => $dto->accessId,
            'structure_id'           => $dto->structureId,
            'company_id'             => $dto->companyId,
            'visibility_scope'       => $dto->visibilityScope,
            'enable_chat_on_profile' => $dto->enableChatOnProfile,
        ], $actorUserId, $actorContext);
    }

    /**
     * @return array<string, mixed>
     */
    public function inspectSchema(AppTier $tier, int $integrationId): array
    {
        $cfg = $this->requireIntegration($tier, $integrationId);
        $effectiveSchema = $this->contextCompiler->resolveEffectiveSchema($cfg);
        $policy = AiHardPolicy::fromJson($cfg->rawHardPolicyJson, $tier);

        return [
            'integration_id'   => $cfg->id,
            'tier'             => $tier->value,
            'is_customized'    => $cfg->isSchemaCustomized,
            'schema_hash'      => $cfg->schemaHash(),
            'effective_schema' => $effectiveSchema,
            'hard_policy'      => $policy->toArray(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function updateSchema(AppTier $tier, int $integrationId, AiSchemaUpdateDto $dto): array
    {
        $this->requireIntegration($tier, $integrationId);

        if ($dto->resetToDefault) {
            $defaultSchema = (string) json_encode(
                DefaultAiSchemaFactory::buildDefaultSchema($tier),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            $defaultPolicy = (string) json_encode(
                AiHardPolicy::defaultsForTier($tier)->toArray(),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            $this->integrationRepo->saveSchemaAndGuardrails(
                $tier,
                $integrationId,
                $defaultSchema,
                $defaultPolicy,
                false
            );

            return $this->inspectSchema($tier, $integrationId);
        }

        $decodedSchema = json_decode($dto->schemaJson, true);
        if (!is_array($decodedSchema)) {
            throw new AiCopilotException('schema_json must be a valid JSON object.', 'ai_invalid_schema_json', 422);
        }
        $decodedPolicy = json_decode($dto->hardPolicyJson, true);
        if (!is_array($decodedPolicy)) {
            throw new AiCopilotException(
                'hard_policy_json must be a valid JSON object.',
                'ai_invalid_policy_json',
                422
            );
        }

        $normalizedPolicy = AiHardPolicy::fromJson($dto->hardPolicyJson, $tier)->toArray();
        $cleanSchemaJson = (string) json_encode(
            $decodedSchema,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        $cleanPolicyJson = (string) json_encode(
            $normalizedPolicy,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        $this->integrationRepo->saveSchemaAndGuardrails(
            $tier,
            $integrationId,
            $cleanSchemaJson,
            $cleanPolicyJson,
            true
        );

        return $this->inspectSchema($tier, $integrationId);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getAuditLogDetail(AppTier $tier, int $logId): ?array
    {
        return $this->auditLogger->findLogDetail($tier, $logId);
    }

    private function requireIntegration(AppTier $tier, int $integrationId): AiIntegrationConfig
    {
        $cfg = $this->integrationRepo->findById($tier, $integrationId);
        if ($cfg === null) {
            throw new AiCopilotException('AI Integration not found on this tier.', 'ai_not_found', 404);
        }

        return $cfg;
    }
}
