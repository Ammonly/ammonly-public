<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Application\Security\AiOutputAndPromptSanitizer;
use App\Core\Assistant\Application\Security\AiSchemaPolicyGuard;
use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Assistant\Domain\Model\AiHardPolicy;
use App\Core\Assistant\Domain\Model\AiIntegrationConfig;
use App\Core\Assistant\Infrastructure\Repository\SqlAiAtlasMetadataReader;
use App\Core\Assistant\Infrastructure\Repository\SqlAiChatAuditLogger;
use App\Core\Assistant\Infrastructure\Repository\SqlAiThreadAndProposalRepository;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Builds interactive Live Action Workspace descriptors (`open_ui_action`) so AI Copilot opens
 * real Ammonly modals/forms/picklist editors/filtered lists prefilled for human confirmation.
 *
 * Enforces `AiSchemaPolicyGuard`, `PermissionGuard` (`canView`/`canAction`), and BOLA snapshot checks
 * BEFORE emitting any UI action payload.
 *
 * @package App\Core\Assistant\Application\Service
 */
final readonly class AiWorkspaceActionBuilderService
{
    private SqlAiAtlasMetadataReader $metadataReader;
    private AiPicklistWorkspaceHelper $picklistHelper;

    public function __construct(
        private PDO $pdo,
        private PermissionGuard $permissionGuard,
        private AiSchemaPolicyGuard $policyGuard,
        private AiPreflightEnricherService $preflightService,
        private AiFormPrefillResolverService $prefillResolver,
        private AiOutputAndPromptSanitizer $sanitizer,
        private SqlAiThreadAndProposalRepository $threadRepo,
        private SqlAiChatAuditLogger $auditLogger,
    ) {
        $this->metadataReader = new SqlAiAtlasMetadataReader($this->pdo);
        $this->picklistHelper = new AiPicklistWorkspaceHelper($this->pdo, $this->permissionGuard, $this->policyGuard);
    }

    /**
     * @param array<string, mixed> $turnCtx
     * @param array<string, mixed> $rawAction
     * @param array{
     *     prompt_tokens: int, completion_tokens: int, total_tokens: int, duration_ms: int, model: string
     * } $usage
     * @return array<string, mixed>
     */
    public function buildWorkspaceActionTurn(
        AppTier $currentTier,
        PermissionContext $humanContext,
        AiIntegrationConfig $config,
        AiHardPolicy $policy,
        array $turnCtx,
        array $rawAction,
        array $usage,
    ): array {
        $actionType = strtolower(trim((string) ($rawAction['action_type'] ?? 'record_form')));

        try {
            $uiAction = match ($actionType) {
                'picklist_value' => $this->picklistHelper->buildPicklistValueAction(
                    $currentTier,
                    $humanContext,
                    $policy,
                    $rawAction
                ),
                'navigate_list' => $this->buildNavigateListAction($currentTier, $humanContext, $policy, $rawAction),
                'print_pdf'     => $this->buildPrintPdfAction($currentTier, $humanContext, $policy, $rawAction),
                default         => $this->buildRecordFormAction(
                    $currentTier,
                    $humanContext,
                    $policy,
                    $rawAction,
                    is_array($turnCtx['page_context'] ?? null) ? $turnCtx['page_context'] : []
                ),
            };
        } catch (AiCopilotException $denied) {
            return $this->recordDeniedAction($currentTier, $humanContext, $config, $turnCtx, $rawAction, $denied);
        }

        /** @var array<string, mixed> $thread */
        $thread = $turnCtx['thread'];
        /** @var list<array{role: string, content: string}> $priorTurns */
        $priorTurns = $turnCtx['prior_turns'];
        $prompt = (string) $turnCtx['prompt'];
        $fallbackMsg = (string) ($uiAction['summary'] ?? 'Prepared interactive workspace window.');
        $rawAssistantMsg = trim((string) ($turnCtx['assistant_text'] ?? ''));
        $safeMsg = $this->sanitizer->sanitizeAssistantMarkdown(
            $rawAssistantMsg !== '' ? $rawAssistantMsg : $fallbackMsg
        );

        $this->threadRepo->appendExchangeToThread(
            $currentTier,
            (int) $thread['id'],
            $humanContext->actorUserId,
            $priorTurns,
            $prompt,
            $safeMsg,
            ['tokens' => $usage['total_tokens'], 'meta' => ['ui_action' => $uiAction]]
        );
        $this->auditLogger->recordInteraction($currentTier, [
            'request_id'        => (string) $turnCtx['corr_id'],
            'thread_id'         => (int) $thread['id'],
            'human_user_id'     => $humanContext->actorUserId,
            'ai_user_id'        => (int) $thread['ai_user_id'],
            'integration_id'    => $config->id,
            'model_identifier'  => $usage['model'],
            'schema_hash'       => $config->schemaHash(),
            'target_module'     => (string) ($uiAction['module'] ?? 'system_picklists'),
            'http_method'       => (string) ($uiAction['http_method'] ?? 'POST'),
            'policy_outcome'    => 'opened_ui_action',
            'prompt'            => $prompt,
            'response'          => $safeMsg,
            'prompt_tokens'     => $usage['prompt_tokens'],
            'completion_tokens' => $usage['completion_tokens'],
            'total_tokens'      => $usage['total_tokens'],
            'duration_ms'       => $usage['duration_ms'],
            'ip_address'        => $humanContext->actorIp,
            'ui_cards'          => [$uiAction],
        ]);

        return [
            'mode'        => 'open_ui_action',
            'thread_uuid' => (string) $thread['thread_uuid'],
            'message'     => $safeMsg,
            'ui_action'   => $uiAction,
            'ui_cards'    => [],
            'proposal'    => null,
            'hints'       => [],
            'tokens_used' => $usage['total_tokens'],
        ];
    }

    /**
     * @param array<string, mixed> $rawAction
     * @param array<string, mixed> $pageContext
     * @return array<string, mixed>
     */
    private function buildRecordFormAction(
        AppTier $tier,
        PermissionContext $ctx,
        AiHardPolicy $policy,
        array $rawAction,
        array $pageContext,
    ): array {
        $module = strtolower(trim((string) ($rawAction['module'] ?? '')));
        $rawMode = strtolower(trim((string) ($rawAction['mode'] ?? 'create')));
        $recordId = isset($rawAction['record_id']) && (int) $rawAction['record_id'] > 0
            ? (int) $rawAction['record_id']
            : null;
        $isEdit = $rawMode === 'edit' && $recordId !== null;
        $httpMethod = $isEdit ? 'PUT' : 'POST';
        $payload = is_array($rawAction['payload'] ?? null) ? $rawAction['payload'] : [];

        $this->policyGuard->assertOperationPermitted($tier, $policy, $httpMethod, $module, null, $payload);
        $requiredCap = $isEdit ? 'edit' : 'create';
        if (!$this->permissionGuard->canAction($ctx, $requiredCap, $module)) {
            throw AiCopilotException::policyDenied(
                sprintf('Your account does not have "%s" permission on module "%s".', $requiredCap, $module),
                'ai_bola_denied'
            );
        }
        if ($isEdit && $recordId !== null) {
            $this->preflightService->computeRecordSnapshotHash($tier, $module, $recordId);
        }

        $resolved = $this->prefillResolver->resolvePrefill($tier, $module, $payload);
        $enriched = $this->preflightService->enrichMutationProposal($tier, $policy, [
            'module'      => $module,
            'http_method' => $httpMethod,
            'payload'     => $resolved['payload'],
        ]);

        [$routeUrl, $moduleLabel] = $this->resolveModuleRouteAndLabel($tier, $module);
        $modalUrl = $isEdit
            ? sprintf('%s/%d/edit?modal=1', $routeUrl, $recordId)
            : sprintf('%s/create?modal=1', $routeUrl);
        $fullUrl = $isEdit
            ? sprintf('%s/%d/edit', $routeUrl, $recordId)
            : sprintf('%s/create', $routeUrl);

        $openFormMod = strtolower(trim((string) ($pageContext['open_form_module'] ?? '')));
        $isLiveRefinement = $openFormMod !== '' && $openFormMod === $module;

        return [
            'action_type'     => $isLiveRefinement ? 'refine_open_form' : 'record_form',
            'mode'            => $isEdit ? 'edit' : 'create',
            'http_method'     => $httpMethod,
            'module'          => $module,
            'module_label'    => $moduleLabel,
            'record_id'       => $recordId,
            'modal_url'       => $modalUrl,
            'full_page_url'   => $fullUrl,
            'prefill'         => $resolved['payload'],
            'relation_labels' => $resolved['relation_labels'],
            'ai_fields'       => array_keys($resolved['payload']),
            'warnings'        => array_values(array_unique([...$resolved['warnings'], ...$enriched['warnings']])),
            'uitype_info'     => $enriched['uitype_info'],
            'summary'         => trim((string) ($rawAction['summary'] ?? "{$moduleLabel}: {$requiredCap}")),
        ];
    }

    /**
     * @param array<string, mixed> $rawAction
     * @return array<string, mixed>
     */
    private function buildNavigateListAction(
        AppTier $tier,
        PermissionContext $ctx,
        AiHardPolicy $policy,
        array $rawAction,
    ): array {
        $module = strtolower(trim((string) ($rawAction['module'] ?? '')));
        $this->policyGuard->assertOperationPermitted($tier, $policy, 'GET', $module);
        if (!$this->permissionGuard->canView($ctx, $module)) {
            throw AiCopilotException::policyDenied(
                sprintf('Access denied to view module "%s".', $module),
                'ai_bola_denied'
            );
        }

        [$routeUrl, $moduleLabel] = $this->resolveModuleRouteAndLabel($tier, $module);
        $params = [];
        if (is_array($rawAction['filters'] ?? null)) {
            foreach ($rawAction['filters'] as $col => $expr) {
                $cleanCol = preg_replace('/\W/', '', (string) $col) ?? '';
                if ($cleanCol !== '' && is_scalar($expr) && trim((string) $expr) !== '') {
                    $params['filter_' . $cleanCol] = trim((string) $expr);
                }
            }
        }
        $search = trim((string) ($rawAction['search'] ?? ''));
        if ($search !== '') {
            $params['search'] = $search;
        }
        $targetUrl = $routeUrl;
        if ($params !== []) {
            $targetUrl = $routeUrl . '?' . http_build_query($params);
        }

        return [
            'action_type'  => 'navigate_list',
            'http_method'  => 'GET',
            'module'       => $module,
            'module_label' => $moduleLabel,
            'target_url'   => $targetUrl,
            'filters'      => $params,
            'summary'      => sprintf('Open %s view', $moduleLabel),
        ];
    }

    /**
     * @param array<string, mixed> $rawAction
     * @return array<string, mixed>
     */
    private function buildPrintPdfAction(
        AppTier $tier,
        PermissionContext $ctx,
        AiHardPolicy $policy,
        array $rawAction,
    ): array {
        $module = strtolower(trim((string) ($rawAction['module'] ?? '')));
        $recordId = (int) ($rawAction['record_id'] ?? 0);
        $this->policyGuard->assertOperationPermitted($tier, $policy, 'GET', $module);
        if (!$this->permissionGuard->canView($ctx, $module) || $recordId <= 0) {
            throw AiCopilotException::policyDenied('Access denied or invalid record ID for PDF preview.');
        }
        $this->preflightService->computeRecordSnapshotHash($tier, $module, $recordId);
        [, $moduleLabel] = $this->resolveModuleRouteAndLabel($tier, $module);

        return [
            'action_type'  => 'print_pdf',
            'http_method'  => 'GET',
            'module'       => $module,
            'module_label' => $moduleLabel,
            'record_id'    => $recordId,
            'print_url'    => sprintf('/pdf/modal/%s/%d', rawurlencode($module), $recordId),
            'summary'      => sprintf('Open PDF preview for %s #%d', $moduleLabel, $recordId),
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveModuleRouteAndLabel(AppTier $tier, string $module): array
    {
        foreach ($this->metadataReader->fetchActiveModules($tier->prefix()) as $row) {
            if (strtolower(trim((string) ($row['name'] ?? ''))) === $module) {
                $route = '/' . ltrim(trim((string) ($row['route_url'] ?? ('/' . $module))), '/');
                $label = trim((string) ($row['label'] ?? $module));

                return [$route, $label !== '' ? $label : $module];
            }
        }

        return ['/' . $module, $module];
    }

    /**
     * @param array<string, mixed> $turnCtx
     * @param array<string, mixed> $rawAction
     * @return array<string, mixed>
     */
    private function recordDeniedAction(
        AppTier $tier,
        PermissionContext $ctx,
        AiIntegrationConfig $config,
        array $turnCtx,
        array $rawAction,
        AiCopilotException $denied,
    ): array {
        /** @var array<string, mixed> $thread */
        $thread = $turnCtx['thread'];
        $safeMsg = $this->sanitizer->sanitizeAssistantMarkdown($denied->getMessage());
        $outcome = $denied->errorCode === 'ai_bola_denied' ? 'denied_cbac' : 'denied_schema';

        $this->threadRepo->appendExchangeToThread(
            $tier,
            (int) $thread['id'],
            $ctx->actorUserId,
            $turnCtx['prior_turns'],
            (string) $turnCtx['prompt'],
            $safeMsg,
            ['tokens' => 0, 'meta' => ['denied' => $outcome]]
        );
        $this->auditLogger->recordInteraction($tier, [
            'request_id'       => (string) $turnCtx['corr_id'],
            'thread_id'        => (int) $thread['id'],
            'human_user_id'    => $ctx->actorUserId,
            'ai_user_id'       => (int) $thread['ai_user_id'],
            'integration_id'   => $config->id,
            'model_identifier' => $config->effectiveModel(),
            'schema_hash'      => $config->schemaHash(),
            'target_module'    => strtolower(trim((string) ($rawAction['module'] ?? 'system_picklists'))),
            'http_method'      => 'POST',
            'policy_outcome'   => $outcome,
            'prompt'           => (string) $turnCtx['prompt'],
            'response'         => $safeMsg,
            'ip_address'       => $ctx->actorIp,
            'error_detail'     => $denied->getMessage(),
        ]);

        return [
            'mode'        => 'denied',
            'outcome'     => $outcome,
            'thread_uuid' => (string) $thread['thread_uuid'],
            'message'     => $safeMsg,
            'ui_cards'    => [],
            'proposal'    => null,
            'hints'       => [],
            'tokens_used' => 0,
        ];
    }
}
