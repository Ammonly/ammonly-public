<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Application\Schema\DefaultAiSchemaFactory;
use App\Core\Assistant\Application\Security\AiOutputAndPromptSanitizer;
use App\Core\Assistant\Application\Security\AiSchemaPolicyGuard;
use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Assistant\Domain\Model\AiHardPolicy;
use App\Core\Assistant\Domain\Model\AiIntegrationConfig;
use App\Core\Assistant\Infrastructure\Repository\SqlAiChatAuditLogger;
use App\Core\Assistant\Infrastructure\Repository\SqlAiThreadAndProposalRepository;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Builds Dry-Run mutation proposals (`POST`/`PUT`/`DELETE`) with anti-TOCTOU snapshot hashes,
 * duplicate preflight warnings, UIType metadata, and chronological audit recording.
 *
 * @package App\Core\Assistant\Application\Service
 */
final readonly class AiMutationProposalCreatorService
{
    public function __construct(
        private AiSchemaPolicyGuard $policyGuard,
        private AiPreflightEnricherService $preflightService,
        private AiOutputAndPromptSanitizer $sanitizer,
        private SqlAiThreadAndProposalRepository $threadRepo,
        private SqlAiChatAuditLogger $auditLogger,
        private AiRuntimeLimitsConfig $limitsConfig = new AiRuntimeLimitsConfig(),
    ) {
    }

    /**
     * @param array{
     *     thread: array<string, mixed>,
     *     prior_turns: list<array{role: string, content: string}>,
     *     prompt: string,
     *     corr_id: string,
     *     assistant_text: string
     * } $turnCtx
     * @param array<string, mixed> $mutation
     * @param array{
     *     prompt_tokens: int, completion_tokens: int, total_tokens: int, duration_ms: int, model: string
     * } $usage
     * @return array<string, mixed>
     */
    public function createProposalTurn(
        AppTier $currentTier,
        PermissionContext $humanContext,
        AiIntegrationConfig $config,
        AiHardPolicy $policy,
        array $turnCtx,
        array $mutation,
        array $usage,
    ): array {
        $thread = $turnCtx['thread'];
        $priorTurns = $turnCtx['prior_turns'];
        $prompt = $turnCtx['prompt'];
        $corrId = $turnCtx['corr_id'];
        $assistantText = $turnCtx['assistant_text'];

        $module = strtolower(trim((string) ($mutation['module'] ?? '')));
        $method = strtoupper(trim((string) ($mutation['http_method'] ?? 'POST')));
        $payload = DefaultAiSchemaFactory::extractMergedPayload($mutation);
        $displayPayload = $payload;
        unset($displayPayload[AiCostInvoiceChatInterceptorService::VERIFIED_META_KEY]);
        $mutation['payload'] = $displayPayload;

        try {
            $targetTier = $this->policyGuard->assertOperationPermitted(
                $currentTier,
                $policy,
                $method,
                $module,
                isset($mutation['target_tier']) ? (string) $mutation['target_tier'] : null,
                $displayPayload
            );
            $recordId = isset($mutation['record_id']) && (int) $mutation['record_id'] > 0
                ? (int) $mutation['record_id']
                : null;
            $targetDiff = $this->preflightService->inspectTargetRecordAndDiff(
                $targetTier,
                $module,
                $method,
                $recordId,
                $displayPayload
            );
            $snapshotHash = $targetDiff['snapshot_hash'];
        } catch (AiCopilotException $denied) {
            $outcome = $denied->errorCode === 'ai_bola_denied' ? 'denied_cbac' : 'denied_schema';

            return $this->recordDeniedTurn($currentTier, $humanContext, $config, [
                'thread'      => $thread,
                'prior_turns' => $priorTurns,
                'prompt'      => $prompt,
                'corr_id'     => $corrId,
            ], [
                'module'  => $module,
                'method'  => $method,
                'outcome' => $outcome,
                'reason'  => $denied->getMessage(),
            ]);
        }

        $enriched = $this->preflightService->enrichMutationProposal($targetTier, $policy, $mutation);
        $confirmMode = $this->policyGuard->resolveEffectiveConfirmationMode($policy, $method, $module);
        $endpoint = ($method === 'POST' || $recordId === null)
            ? "/api/v1/records/{$module}"
            : "/api/v1/records/{$module}/{$recordId}";
        $rawSummary = trim((string) ($mutation['summary'] ?? ($assistantText ?: "{$method} {$module}")));
        $summary = $this->sanitizer->sanitizeAssistantMarkdown($rawSummary);

        $created = $this->threadRepo->createProposal($currentTier, [
            'thread_id'         => (int) $thread['id'],
            'human_user_id'     => $humanContext->actorUserId,
            'ai_user_id'        => (int) $thread['ai_user_id'],
            'integration_id'    => $config->id,
            'target_tier'       => $targetTier->value,
            'target_module'     => $module,
            'http_method'       => $method,
            'endpoint_path'     => $endpoint,
            'target_record_id'  => $recordId,
            'target_label'      => $targetDiff['target_label'],
            'changes'           => $targetDiff['changes'],
            'confirmation_mode' => $confirmMode,
            'snapshot_hash'     => $snapshotHash,
            'summary_text'      => $summary,
            'payload'           => $payload,
            'warnings'          => $enriched['warnings'],
            'follow_ups'        => $enriched['follow_ups'],
        ], $this->limitsConfig->proposalTtlMinutes($currentTier));

        $proposalCard = [
            'proposal_token'    => $created['proposal_token'],
            'expires_at'        => $created['expires_at'],
            'target_tier'       => $targetTier->value,
            'target_module'     => $module,
            'http_method'       => $method,
            'target_record_id'  => $recordId,
            'target_label'      => $targetDiff['target_label'],
            'changes'           => $targetDiff['changes'],
            'confirmation_mode' => $confirmMode,
            'summary'           => $summary,
            'payload'           => $displayPayload,
            'uitype_info'       => $enriched['uitype_info'],
            'warnings'          => $enriched['warnings'],
            'follow_ups'        => $enriched['follow_ups'],
        ];
        $safeMsg = $this->sanitizer->sanitizeAssistantMarkdown($assistantText !== '' ? $assistantText : $summary);

        $this->threadRepo->appendExchangeToThread(
            $currentTier,
            (int) $thread['id'],
            $humanContext->actorUserId,
            $priorTurns,
            $prompt,
            $safeMsg,
            [
                'tokens'    => $usage['total_tokens'],
                'user_meta' => is_array($turnCtx['user_meta'] ?? null) ? $turnCtx['user_meta'] : [],
                'meta'      => ['proposal' => $proposalCard],
            ]
        );
        $this->auditLogger->recordInteraction($currentTier, [
            'request_id'        => $corrId,
            'thread_id'         => (int) $thread['id'],
            'proposal_id'       => $created['id'],
            'human_user_id'     => $humanContext->actorUserId,
            'ai_user_id'        => (int) $thread['ai_user_id'],
            'integration_id'    => $config->id,
            'model_identifier'  => $usage['model'],
            'schema_hash'       => $config->schemaHash(),
            'target_module'     => $module,
            'http_method'       => $method,
            'policy_outcome'    => 'proposed_mutation',
            'prompt'            => $prompt,
            'response'          => $safeMsg,
            'prompt_tokens'     => $usage['prompt_tokens'],
            'completion_tokens' => $usage['completion_tokens'],
            'total_tokens'      => $usage['total_tokens'],
            'duration_ms'       => $usage['duration_ms'],
            'ip_address'        => $humanContext->actorIp,
            'ui_cards'          => [$proposalCard],
        ]);

        return [
            'mode'        => 'propose_mutation',
            'thread_uuid' => (string) $thread['thread_uuid'],
            'message'     => $safeMsg,
            'ui_cards'    => [],
            'proposal'    => $proposalCard,
            'hints'       => [],
            'tokens_used' => $usage['total_tokens'],
        ];
    }

    /**
     * @param array{
     *     thread: array<string, mixed>,
     *     prior_turns: list<array{role: string, content: string}>,
     *     prompt: string,
     *     corr_id: string
     * } $turnCtx
     * @param array{module: string, method: string, outcome: string, reason: string} $denial
     * @return array<string, mixed>
     */
    public function recordDeniedTurn(
        AppTier $currentTier,
        PermissionContext $humanContext,
        AiIntegrationConfig $config,
        array $turnCtx,
        array $denial,
    ): array {
        $thread = $turnCtx['thread'];
        $safeMsg = $this->sanitizer->sanitizeAssistantMarkdown($denial['reason']);

        $this->threadRepo->appendExchangeToThread(
            $currentTier,
            (int) $thread['id'],
            $humanContext->actorUserId,
            $turnCtx['prior_turns'],
            $turnCtx['prompt'],
            $safeMsg,
            ['tokens' => 0, 'meta' => ['denied' => $denial['outcome']]]
        );
        $this->auditLogger->recordInteraction($currentTier, [
            'request_id'       => $turnCtx['corr_id'],
            'thread_id'        => (int) $thread['id'],
            'human_user_id'    => $humanContext->actorUserId,
            'ai_user_id'        => (int) $thread['ai_user_id'],
            'integration_id'   => $config->id,
            'model_identifier' => $config->effectiveModel(),
            'schema_hash'      => $config->schemaHash(),
            'target_module'    => $denial['module'],
            'http_method'      => $denial['method'],
            'policy_outcome'   => $denial['outcome'],
            'prompt'           => $turnCtx['prompt'],
            'response'         => $safeMsg,
            'ip_address'       => $humanContext->actorIp,
            'error_detail'     => $denial['reason'],
        ]);

        return [
            'mode'        => 'denied',
            'outcome'     => $denial['outcome'],
            'thread_uuid' => (string) $thread['thread_uuid'],
            'message'     => $safeMsg,
            'ui_cards'    => [],
            'proposal'    => null,
            'hints'       => [],
            'tokens_used' => 0,
        ];
    }
}
