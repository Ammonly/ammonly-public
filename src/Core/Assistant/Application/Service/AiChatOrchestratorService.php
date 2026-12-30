<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Assistant\Application\Schema\TierAiContextCompiler;
use App\Core\Assistant\Application\Security\{
    AiChatAttachmentSanitizer, AiChatAvailabilityGate, AiOutputAndPromptSanitizer, AiSchemaPolicyGuard
};
use App\Core\Assistant\Domain\Model\{AiHardPolicy, AiIntegrationConfig, LlmChatAttachment, LlmCompletionResult};
use App\Core\Assistant\Infrastructure\Repository\{SqlAiChatAuditLogger, SqlAiThreadAndProposalRepository};
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use Yiisoft\Session\SessionInterface;

/**
 * End-to-end conversational AI orchestrator strictly scoped to `$currentTier`.
 *
 * @package App\Core\Assistant\Application\Service
 */
final readonly class AiChatOrchestratorService
{
    private AiMutationProposalCreatorService $proposalCreator;
    private AiBatchQueryExecutorService $batchQueryExecutor;

    public function __construct(
        private AiChatAvailabilityGate $availabilityGate,
        private AiSchemaPolicyGuard $policyGuard,
        private TierAiContextCompiler $contextCompiler,
        private AiOutputAndPromptSanitizer $sanitizer,
        private LlmGatewayService $llmGateway,
        private AiPreflightEnricherService $preflightService,
        private SqlAiThreadAndProposalRepository $threadRepo,
        private SqlAiChatAuditLogger $auditLogger,
        private TierApiClientInterface $apiClient,
        private AiRuntimeLimitsConfig $limitsConfig = new AiRuntimeLimitsConfig(),
        private ?SessionInterface $session = null,
        ?AiMutationProposalCreatorService $proposalCreator = null,
        ?AiBatchQueryExecutorService $batchQueryExecutor = null,
        private ?AiWorkspaceActionBuilderService $workspaceBuilder = null,
        private ?AiCostInvoiceChatInterceptorService $costInvoiceInterceptor = null,
    ) {
        $this->proposalCreator = $proposalCreator ?? new AiMutationProposalCreatorService(
            $this->policyGuard, $this->preflightService, $this->sanitizer,
            $this->threadRepo, $this->auditLogger, $this->limitsConfig
        );
        $this->batchQueryExecutor = $batchQueryExecutor ?? new AiBatchQueryExecutorService(
            $this->policyGuard, $this->apiClient, $this->limitsConfig
        );
    }

    /**
     * @param array<string, mixed> $pageContext
     * @return array<string, mixed>
     */
    public function handleUserPrompt(
        AppTier $currentTier,
        PermissionContext $humanContext,
        string $rawPrompt,
        ?int $requestedAiUserId = null,
        ?string $threadUuid = null,
        array $pageContext = [],
        string $locale = 'en',
    ): array {
        [$assistantDto, $config] = $this->availabilityGate->assertAssistantAuthorized(
            $currentTier, $humanContext, $requestedAiUserId
        );
        $attachments = (new AiChatAttachmentSanitizer($this->sanitizer))
            ->validateAndNormalizeList($pageContext['attachments'] ?? null);
        $effectiveRaw = (trim($rawPrompt) === '' && $attachments !== []) ? 'Analyze the attached files.' : $rawPrompt;
        $prompt = $this->sanitizer->validateAndNormalizePrompt($currentTier, $effectiveRaw);
        $attMeta = array_map(static fn(LlmChatAttachment $a): array => $a->toMetaArray(), $attachments);
        $pageContext['validated_attachments'] = $attachments;
        $rawReqId = trim((string) ($pageContext['request_id'] ?? $humanContext->requestId ?? ''));
        $corrId = $rawReqId !== '' ? $rawReqId : bin2hex(random_bytes(12));
        $thread = $this->threadRepo->createOrLoadThread(
            $currentTier, $threadUuid, $humanContext->actorUserId, $assistantDto->aiUserId,
            $config->id, $prompt, $pageContext
        );
        [$priorTurns, $priorTainted, $priorAttTainted] = AiChatAttachmentSanitizer::decodePriorTurnsAndTaint(
            (string) ($thread['turns_json'] ?? '[]')
        );
        $policy = AiHardPolicy::fromJson($config->rawHardPolicyJson, $currentTier);
        if ($priorAttTainted || $attachments !== []) {
            $policy = $policy->withUntrustedAttachmentFirewall();
            $pageContext['attachment_tainted'] = true;
        }
        if ($priorTainted || trim((string) ($pageContext['external_clip'] ?? '')) !== '') {
            $policy = $policy->withExternalWebClipFirewall();
            $pageContext['web_clip_tainted'] = true;
        }
        $this->session?->close();
        $auditPrompt = $attachments !== []
            ? ($prompt . ' ' . AiChatAttachmentSanitizer::formatAuditSummary($attachments)) : $prompt;
        $userMeta = $attMeta !== [] ? ['attachments' => $attMeta] : [];
        if ($this->costInvoiceInterceptor !== null && $attachments !== []) {
            $intercepted = $this->costInvoiceInterceptor->tryInterceptCostInvoiceTurn(
                $currentTier, $humanContext, $config, $policy, [
                    'attachments' => $attachments, 'raw_prompt' => $rawPrompt, 'prompt' => $prompt,
                    'audit_prompt' => $auditPrompt, 'page_context' => $pageContext, 'locale' => $locale,
                    'ai_user_id' => $assistantDto->aiUserId, 'corr_id' => $corrId, 'thread' => $thread,
                    'prior_turns' => $priorTurns, 'user_meta' => $userMeta, 'assistant_dto' => $assistantDto->toArray(),
                ]
            );
            if ($intercepted !== null) {
                return $intercepted;
            }
        }

        $req1 = $this->contextCompiler->compileCompletionRequest(
            $config, $humanContext, $prompt, $priorTurns, $pageContext, null, $locale
        );
        [$res1, $env1] = $this->llmGateway->completeStructured($config, $req1, $humanContext->actorUserId);
        $turnCtx = [
            'thread' => $thread, 'prior_turns' => $priorTurns, 'prompt' => $prompt, 'audit_prompt' => $auditPrompt,
            'attachment_meta' => $attMeta, 'user_meta' => $userMeta,
            'page_context' => $pageContext, 'locale' => $locale, 'corr_id' => $corrId,
            'assistant_dto' => $assistantDto->toArray(), 'step1_tokens' => $res1->totalTokens,
            'step1_duration' => $res1->durationMs, 'assistant_text' => (string) ($env1['assistant_message'] ?? ''),
        ];

        return $this->dispatchStepOneIntent($currentTier, $humanContext, $config, $policy, $turnCtx, $res1, $env1);
    }

    /**
     * @param array<string, mixed> $turnCtx
     * @param array<string, mixed> $env1
     * @return array<string, mixed>
     */
    private function dispatchStepOneIntent(
        AppTier $tier,
        PermissionContext $humanCtx,
        AiIntegrationConfig $config,
        AiHardPolicy $policy,
        array $turnCtx,
        LlmCompletionResult $res1,
        array $env1,
    ): array {
        $intent = (string) ($env1['intent'] ?? 'direct_answer');
        $querySpecs = $this->batchQueryExecutor->extractQuerySpecs($env1);
        if ($intent === 'query_api' && $querySpecs !== []) {
            return $this->handleQueryIntent($tier, $humanCtx, $config, $policy, $turnCtx, $querySpecs);
        }
        $actionFollowup = $this->dispatchActionOrMutation(
            $tier, $humanCtx, $config, $policy, $turnCtx, $env1, $this->extractUsageMap($res1)
        );
        if ($actionFollowup !== null) {
            return $actionFollowup;
        }

        return ($intent === 'switch_tier' && is_array($env1['switch_tier'] ?? null))
            ? $this->handleSwitchTierIntent($tier, $humanCtx, $config, $turnCtx, $res1, $env1)
            : $this->finalizeDirectAnswerTurn($tier, $humanCtx, $config, $turnCtx, $res1, $env1);
    }

    /**
     * @param array<string, mixed> $turnCtx
     * @param array<string, mixed> $envelope
     * @param array{
     *     prompt_tokens: int, completion_tokens: int, total_tokens: int, duration_ms: int, model: string
     * } $usage
     * @return ?array<string, mixed>
     */
    private function dispatchActionOrMutation(
        AppTier $tier, PermissionContext $humanCtx, AiIntegrationConfig $config,
        AiHardPolicy $policy, array $turnCtx, array $envelope, array $usage,
    ): ?array {
        $intent = (string) ($envelope['intent'] ?? '');
        $hasAction = $intent === 'open_ui_action'
            && is_array($envelope['ui_action'] ?? null)
            && $this->workspaceBuilder !== null;
        if ($hasAction) {
            return $this->workspaceBuilder->buildWorkspaceActionTurn(
                $tier, $humanCtx, $config, $policy, $turnCtx, $envelope['ui_action'], $usage
            );
        }
        if ($intent === 'propose_mutation' && is_array($envelope['mutation'] ?? null)) {
            return $this->proposalCreator->createProposalTurn(
                $tier, $humanCtx, $config, $policy, $turnCtx, $envelope['mutation'], $usage
            );
        }

        return null;
    }

    /**
     * @param array<string, mixed>       $turnCtx
     * @param list<array<string, mixed>> $querySpecs
     * @return array<string, mixed>
     */
    private function handleQueryIntent(
        AppTier $currentTier, PermissionContext $humanContext, AiIntegrationConfig $config,
        AiHardPolicy $policy, array $turnCtx, array $querySpecs,
    ): array {
        /** @var array<string, mixed> $thread */
        $thread = $turnCtx['thread'];
        /** @var list<array{role: string, content: string}> $priorTurns */
        $priorTurns = $turnCtx['prior_turns'];
        $prompt = (string) $turnCtx['prompt'];
        /** @var array<string, mixed> $pageContext */
        $pageContext = $turnCtx['page_context'];

        $batch = $this->batchQueryExecutor->executeBatch($currentTier, $policy, $querySpecs);
        if (!$batch['ok'] && $batch['denial'] !== null) {
            return $this->proposalCreator->recordDeniedTurn($currentTier, $humanContext, $config, [
                'thread' => $thread, 'prior_turns' => $priorTurns,
                'prompt' => $prompt, 'corr_id' => (string) $turnCtx['corr_id'],
            ], $batch['denial']);
        }

        $req2 = $this->contextCompiler->compileCompletionRequest(
            $config, $humanContext, $prompt, $priorTurns, $pageContext,
            $batch['observation'], (string) $turnCtx['locale']
        );
        [$res2, $env2] = $this->llmGateway->completeStructured($config, $req2, $humanContext->actorUserId);
        $usage = $this->extractUsageMap($res2);
        $usage['total_tokens'] += (int) $turnCtx['step1_tokens'];
        $usage['duration_ms'] += (int) $turnCtx['step1_duration'];
        $turnCtx['assistant_text'] = (string) ($env2['assistant_message'] ?? '');

        $actionFollowup = $this->dispatchActionOrMutation(
            $currentTier, $humanContext, $config, $policy, $turnCtx, $env2, $usage
        );
        if ($actionFollowup !== null) {
            return $actionFollowup;
        }

        $safeAnswer = $this->sanitizer->sanitizeAssistantMarkdown($turnCtx['assistant_text']);
        $moduleRoutes = $this->contextCompiler->resolveModuleRouteMap($currentTier);
        $uiCards = $this->sanitizer->sanitizeUiCards($env2['ui_cards'] ?? null, $moduleRoutes);
        $hints = count($querySpecs) === 1
            ? $this->preflightService->evaluatePostReadHints(
                $currentTier, $policy, $batch['primary_spec'], $batch['observation']
            )
            : [];

        $taintMeta = $this->buildTaintMeta($pageContext);
        $this->threadRepo->appendExchangeToThread(
            $currentTier, (int) $thread['id'], $humanContext->actorUserId, $priorTurns, $prompt, $safeAnswer,
            [
                'tokens' => $usage['total_tokens'], 'user_meta' => $turnCtx['user_meta'] ?? [],
                'meta' => ['ui_cards' => $uiCards, 'hints' => $hints] + $taintMeta,
            ]
        );
        $this->recordGetAudit($currentTier, $humanContext, $config, $turnCtx, $res2, [
            'response'      => $safeAnswer,
            'ui_cards'      => $uiCards,
            'target_module' => $batch['primary_module'],
            'total_tokens'  => $usage['total_tokens'],
            'duration_ms'   => $usage['duration_ms'],
            'subrequests'   => $batch['subrequests'],
        ]);

        return [
            'mode' => 'direct_answer', 'thread_uuid' => (string) $thread['thread_uuid'],
            'message' => $safeAnswer, 'ui_cards' => $uiCards, 'proposal' => null,
            'hints' => $hints, 'tokens_used' => $usage['total_tokens'], 'used_fallback' => $res2->usedFallback,
        ];
    }

    /**
     * @param array<string, mixed> $turnCtx
     * @param array<string, mixed> $env
     * @return array<string, mixed>
     */
    private function handleSwitchTierIntent(
        AppTier $currentTier, PermissionContext $humanContext, AiIntegrationConfig $config,
        array $turnCtx, LlmCompletionResult $res, array $env,
    ): array {
        $rawTarget = is_array($env['switch_tier'] ?? null) ? (string) ($env['switch_tier']['tier'] ?? '') : '';
        $targetTier = AppTier::tryFromProfile(trim($rawTarget));
        $canSwitch = $humanContext->actorTierId === 1 && $targetTier !== null && $targetTier !== $currentTier;
        $tierSwitchCard = $canSwitch
            ? [
                'target_tier'  => $targetTier->value,
                'target_label' => $targetTier->label(),
                'url'          => '/dashboard?tier=' . rawurlencode($targetTier->folderName()),
            ]
            : null;
        if (trim((string) ($env['assistant_message'] ?? '')) === '') {
            $env['assistant_message'] = $canSwitch
                ? sprintf('Ready to switch active tier to %s.', $targetTier->label())
                : sprintf('Active tier remains %s.', $currentTier->label());
        }

        $out = $this->finalizeDirectAnswerTurn($currentTier, $humanContext, $config, $turnCtx, $res, $env);
        $out['tier_switch'] = $tierSwitchCard;

        return $out;
    }

    /**
     * @param array<string, mixed> $turnCtx
     * @param array<string, mixed> $env
     * @return array<string, mixed>
     */
    private function finalizeDirectAnswerTurn(
        AppTier $currentTier, PermissionContext $humanContext, AiIntegrationConfig $config,
        array $turnCtx, LlmCompletionResult $res, array $env,
    ): array {
        /** @var array<string, mixed> $thread */
        $thread = $turnCtx['thread'];
        /** @var list<array{role: string, content: string}> $priorTurns */
        $priorTurns = $turnCtx['prior_turns'];
        $prompt = (string) $turnCtx['prompt'];
        $rawAnswer = (string) ($env['assistant_message'] ?? $res->rawText);
        $safeAnswer = $this->sanitizer->sanitizeAssistantMarkdown($rawAnswer);
        $uiCards = $this->sanitizer->sanitizeUiCards(
            $env['ui_cards'] ?? null, $this->contextCompiler->resolveModuleRouteMap($currentTier)
        );

        $taintMeta = $this->buildTaintMeta(is_array($turnCtx['page_context'] ?? null) ? $turnCtx['page_context'] : []);
        $this->threadRepo->appendExchangeToThread(
            $currentTier, (int) $thread['id'], $humanContext->actorUserId, $priorTurns, $prompt, $safeAnswer,
            [
                'tokens' => $res->totalTokens, 'user_meta' => $turnCtx['user_meta'] ?? [],
                'meta' => ['ui_cards' => $uiCards] + $taintMeta,
            ]
        );
        $this->recordGetAudit($currentTier, $humanContext, $config, $turnCtx, $res, [
            'response' => $safeAnswer,
            'ui_cards' => $uiCards,
        ]);

        return [
            'mode' => 'direct_answer', 'thread_uuid' => (string) $thread['thread_uuid'],
            'assistant' => $turnCtx['assistant_dto'], 'message' => $safeAnswer, 'ui_cards' => $uiCards,
            'proposal' => null, 'hints' => [],
            'tokens_used' => $res->totalTokens, 'used_fallback' => $res->usedFallback,
        ];
    }

    /** @param array<string, mixed> $turnCtx @param array<string, mixed> $overrides */
    private function recordGetAudit(
        AppTier $tier, PermissionContext $humanCtx, AiIntegrationConfig $config,
        array $turnCtx, LlmCompletionResult $res, array $overrides,
    ): void {
        /** @var array<string, mixed> $thread */
        $thread = $turnCtx['thread'];
        /** @var array<string, mixed> $pageCtx */
        $pageCtx = $turnCtx['page_context'];
        $this->auditLogger->recordInteraction($tier, array_merge([
            'request_id' => (string) $turnCtx['corr_id'], 'thread_id' => (int) $thread['id'],
            'human_user_id' => $humanCtx->actorUserId, 'ai_user_id' => (int) $thread['ai_user_id'],
            'integration_id' => $res->integrationId ?: $config->id, 'model_identifier' => $res->modelUsed,
            'schema_hash' => $config->schemaHash(), 'context_module' => $pageCtx['module'] ?? null,
            'context_record_id' => $pageCtx['record_id'] ?? null, 'http_method' => 'GET',
            'policy_outcome' => 'executed_get',
            'prompt' => (string) ($turnCtx['audit_prompt'] ?? $turnCtx['prompt']),
            'prompt_tokens' => $res->promptTokens, 'completion_tokens' => $res->completionTokens,
            'total_tokens' => $res->totalTokens, 'duration_ms' => $res->durationMs, 'ip_address' => $humanCtx->actorIp,
        ], $overrides));
    }

    /**
     * @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int, duration_ms: int, model: string}
     */
    private function extractUsageMap(LlmCompletionResult $res): array
    {
        return [
            'prompt_tokens' => $res->promptTokens, 'completion_tokens' => $res->completionTokens,
            'total_tokens' => $res->totalTokens, 'duration_ms' => $res->durationMs, 'model' => $res->modelUsed,
        ];
    }

    /** @param array<string, mixed> $pageContext @return array<string, bool> */
    private function buildTaintMeta(array $pageContext): array
    {
        $meta = [];
        if (!empty($pageContext['web_clip_tainted'])) {
            $meta['web_clip_tainted'] = true;
        }
        if (!empty($pageContext['attachment_tainted'])) {
            $meta['attachment_tainted'] = true;
        }

        return $meta;
    }
}
