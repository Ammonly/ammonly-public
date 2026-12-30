<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use PDO;
use App\Core\Api\Client\{TierApiClientInterface, TierApiResponse};
use App\Core\Assistant\Application\Security\{AiChatAvailabilityGate, AiSchemaPolicyGuard};
use App\Core\Assistant\Domain\Model\{AiHardPolicy, AiIntegrationConfig};
use App\Core\Assistant\Infrastructure\Repository\{SqlAiChatAuditLogger, SqlAiThreadAndProposalRepository};
use App\Core\Assistant\Application\Context\AiExecutionAttributionContext;
use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfileMfaPermissionRepositoryInterface;
use App\Modules\Workspace\Accounting\CostInvoices\Infrastructure\Repository\SqlCostInvoiceImportPersistenceRepository;
use Yiisoft\Session\SessionInterface;

/**
 * Atomically confirms or rejects pending AI mutation proposals (`SELECT ... FOR UPDATE`),
 * enforcing `snapshot_hash` optimistic locking, two-request `double_confirm`, and Profile MFA.
 */
final readonly class AiProposalConfirmationService
{
    private const int MFA_STEP_UP_WINDOW_SECONDS = 300;

    public function __construct(
        private PDO $pdo,
        private SqlAiThreadAndProposalRepository $proposalRepo,
        private AiChatAvailabilityGate $availabilityGate,
        private AiSchemaPolicyGuard $policyGuard,
        private AiPreflightEnricherService $preflightService,
        private TierApiClientInterface $apiClient,
        private SqlAiChatAuditLogger $auditLogger,
        private ?ProfileMfaPermissionRepositoryInterface $mfaProfileRepo = null,
        private ?SessionInterface $session = null,
    ) {
    }

    /**
     * @param list<string> $selectedFollowUps
     * @return array<string, mixed>
     */
    public function confirmProposal(
        AppTier $currentTier,
        PermissionContext $humanContext,
        string $proposalToken,
        array $selectedFollowUps = [],
        bool $secondStepConfirmed = false,
        string $requestId = '',
    ): array {
        if (!$humanContext->isAuthenticated()) {
            throw AiCopilotException::unauthenticated();
        }

        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $userId = $humanContext->actorUserId;
            $proposal = $this->loadValidPendingProposal($currentTier, $proposalToken, $userId, $ownTx);
            $stepResult = $this->checkDoubleConfirmGate($currentTier, $proposal, $secondStepConfirmed, $ownTx);
            if ($stepResult !== null) {
                return $stepResult;
            }

            $outcome = $this->executeLockedProposal(
                $currentTier,
                $humanContext,
                $proposal,
                $selectedFollowUps,
                $requestId,
                $ownTx
            );
            $this->commitIfOwned($ownTx);

            return $outcome;
        } catch (Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function rejectProposal(
        AppTier $currentTier,
        PermissionContext $humanContext,
        string $proposalToken,
    ): bool {
        if (!$humanContext->isAuthenticated()) {
            throw AiCopilotException::unauthenticated();
        }
        $proposal = $this->proposalRepo->lockProposalForUser($currentTier, $proposalToken, $humanContext->actorUserId);
        if ($proposal === null || (string) $proposal['status'] !== 'pending') {
            return false;
        }
        $this->proposalRepo->markProposalResolved($currentTier, (int) $proposal['id'], 'rejected');

        return true;
    }

    /** @return array<string, mixed> */
    private function loadValidPendingProposal(
        AppTier $currentTier,
        string $proposalToken,
        int $humanUserId,
        bool $ownTx,
    ): array {
        $proposal = $this->proposalRepo->lockProposalForUser($currentTier, $proposalToken, $humanUserId);
        if ($proposal === null) {
            throw AiCopilotException::proposalExpired();
        }
        if ((string) $proposal['status'] !== 'pending') {
            $this->commitIfOwned($ownTx);
            throw AiCopilotException::proposalExpired();
        }
        if (strtotime((string) $proposal['expires_at']) < time()) {
            $this->proposalRepo->markProposalResolved($currentTier, (int) $proposal['id'], 'expired');
            $this->commitIfOwned($ownTx);
            throw AiCopilotException::proposalExpired();
        }

        return $proposal;
    }

    /** @param array<string, mixed> $proposal @return array<string, mixed>|null */
    private function checkDoubleConfirmGate(
        AppTier $currentTier,
        array $proposal,
        bool $secondStepConfirmed,
        bool $ownTx,
    ): ?array {
        $isDouble = (string) $proposal['confirmation_mode'] === 'double_confirm'
            || strtoupper((string) $proposal['http_method']) === 'DELETE';
        $step = (int) ($proposal['confirmation_step'] ?? 0);
        if (!$isDouble || ($step > 0 && $secondStepConfirmed)) {
            return null;
        }
        if ($step === 0) {
            $this->proposalRepo->advanceDoubleConfirmStep($currentTier, (int) $proposal['id']);
        }
        $this->commitIfOwned($ownTx);

        return [
            'status'                  => 'awaiting_second_confirm',
            'requires_second_confirm' => true,
            'proposal_token'          => (string) $proposal['proposal_token'],
            'message'                 => $step === 0
                ? 'Step 1 acknowledged. Please confirm final execution.'
                : 'Final confirmation flag is required to execute this proposal.',
        ];
    }

    /** @param array<string, mixed> $proposal @param list<string> $selectedFollowUps @return array<string, mixed> */
    private function executeLockedProposal(
        AppTier $currentTier,
        PermissionContext $humanContext,
        array $proposal,
        array $selectedFollowUps,
        string $requestId,
        bool $ownTx,
    ): array {
        $aiUserId = (int) $proposal['ai_user_id'];
        [, $config] = $this->availabilityGate->assertAssistantAuthorized($currentTier, $humanContext, $aiUserId);
        $policy = AiHardPolicy::fromJson($config->rawHardPolicyJson, $currentTier);
        $decoded = json_decode((string) ($proposal['payload_json'] ?? '{}'), true);
        $payloadArr = is_array($decoded) ? $decoded : [];
        $metaKey = AiCostInvoiceChatInterceptorService::VERIFIED_META_KEY;
        $verifiedMeta = is_array($payloadArr[$metaKey] ?? null) ? $payloadArr[$metaKey] : [];
        unset($payloadArr[$metaKey]);
        $method = strtoupper((string) $proposal['http_method']);
        $moduleName = (string) $proposal['target_module'];

        $targetTier = $this->policyGuard->assertOperationPermitted(
            $currentTier, $policy, $method, $moduleName, (string) $proposal['target_tier'], $payloadArr
        );
        $this->assertProfileMfaIfRequired($humanContext, $moduleName, $method);
        $this->verifySnapshotUnchanged($currentTier, $targetTier, $proposal, $moduleName, $ownTx);

        $endpoint = (string) $proposal['endpoint_path'];
        $idemKey = 'ai-prop-' . substr((string) $proposal['proposal_token'], 0, 32);
        $apiResp = AiExecutionAttributionContext::runWithAiCreator(
            $aiUserId,
            fn(): TierApiResponse => $this->dispatchMutation($targetTier, $method, $endpoint, $payloadArr, $idemKey)
        );
        if (!$apiResp->isSuccessful()) {
            $this->failConfirmedMutation($currentTier, $humanContext, $config, $proposal, $apiResp, [
                'follow_ups' => $selectedFollowUps, 'request_id' => $requestId, 'own_tx' => $ownTx,
            ]);
        }
        $this->applyVerifiedCostInvoiceMeta($targetTier, $method, $moduleName, $apiResp->data, $verifiedMeta);

        $summary = (string) $proposal['summary_text'];
        $followUps = $this->executeSelectedFollowUps($targetTier, $aiUserId, $selectedFollowUps, $summary);
        $resultData = ['primary' => $apiResp->data, 'follow_ups' => $followUps];
        $propId = (int) $proposal['id'];
        $this->proposalRepo->markProposalResolved($currentTier, $propId, 'confirmed', $selectedFollowUps, $resultData);
        $this->recordProposalAudit($currentTier, $humanContext, $config, $proposal, [
            'request_id'  => $requestId,
            'outcome'     => 'confirmed_mutation',
            'response'    => 'Confirmed and applied via API v1.',
            'subrequests' => $resultData,
        ]);

        return [
            'status'     => 'confirmed',
            'module'     => $moduleName,
            'method'     => $method,
            'data'       => $apiResp->data,
            'follow_ups' => $followUps,
        ];
    }

    /** @param array<string, mixed> $proposal */
    private function verifySnapshotUnchanged(
        AppTier $currentTier,
        AppTier $targetTier,
        array $proposal,
        string $moduleName,
        bool $ownTx,
    ): void {
        $targetRecordId = isset($proposal['target_record_id']) ? (int) $proposal['target_record_id'] : 0;
        $expectedHash = isset($proposal['snapshot_hash']) ? (string) $proposal['snapshot_hash'] : '';
        if ($expectedHash === '' || $targetRecordId <= 0) {
            return;
        }
        $liveHash = $this->preflightService->computeRecordSnapshotHash($targetTier, $moduleName, $targetRecordId);
        if (!hash_equals($expectedHash, $liveHash)) {
            $this->proposalRepo->markProposalResolved($currentTier, (int) $proposal['id'], 'conflict');
            $this->commitIfOwned($ownTx);
            throw AiCopilotException::proposalConflict(
                'Target record was modified by another user since this proposal was generated. '
                . 'Please ask AI Copilot for a fresh proposal.'
            );
        }
    }

    /**
     * @param array<string, mixed> $proposal
     * @param array{follow_ups: list<string>, request_id: string, own_tx: bool} $execMeta
     */
    private function failConfirmedMutation(
        AppTier $currentTier,
        PermissionContext $humanContext,
        AiIntegrationConfig $config,
        array $proposal,
        TierApiResponse $apiResp,
        array $execMeta,
    ): never {
        $outcome = in_array($apiResp->statusCode, [401, 403], true) ? 'denied_cbac' : 'error';
        $errPayload = ['status_code' => $apiResp->statusCode, 'error' => $apiResp->error];
        $this->proposalRepo->markProposalResolved(
            $currentTier,
            (int) $proposal['id'],
            'failed',
            $execMeta['follow_ups'],
            $errPayload
        );
        $this->recordProposalAudit($currentTier, $humanContext, $config, $proposal, [
            'request_id'   => $execMeta['request_id'],
            'outcome'      => $outcome,
            'response'     => (string) ($apiResp->error ?? 'Sub-request failed'),
            'error_detail' => $apiResp->error,
        ]);
        $this->commitIfOwned($execMeta['own_tx']);
        throw AiCopilotException::policyDenied(
            $apiResp->error ?? 'Operation rejected by user permissions or validation.',
            $outcome
        );
    }

    /** @param array<string, mixed> $proposal @param array<string, mixed> $extra */
    private function recordProposalAudit(
        AppTier $currentTier,
        PermissionContext $humanContext,
        AiIntegrationConfig $config,
        array $proposal,
        array $extra,
    ): void {
        $reqId = (string) ($extra['request_id'] ?? '');
        $this->auditLogger->recordInteraction($currentTier, [
            'request_id'       => $reqId !== '' ? $reqId : bin2hex(random_bytes(12)),
            'thread_id'        => (int) $proposal['thread_id'],
            'proposal_id'      => (int) $proposal['id'],
            'human_user_id'    => $humanContext->actorUserId,
            'ai_user_id'       => (int) $proposal['ai_user_id'],
            'integration_id'   => $config->id,
            'model_identifier' => $config->effectiveModel(),
            'schema_hash'      => $config->schemaHash(),
            'target_module'    => (string) $proposal['target_module'],
            'http_method'      => strtoupper((string) $proposal['http_method']),
            'policy_outcome'   => (string) $extra['outcome'],
            'prompt'           => 'CONFIRM PROPOSAL: ' . (string) $proposal['summary_text'],
            'response'         => (string) $extra['response'],
            'ip_address'       => $humanContext->actorIp,
            'subrequests'      => $extra['subrequests'] ?? null,
            'error_detail'     => $extra['error_detail'] ?? null,
        ]);
    }

    private function commitIfOwned(bool $ownTx): void
    {
        if ($ownTx && $this->pdo->inTransaction()) {
            $this->pdo->commit();
        }
    }

    /** @param array<string, mixed> $respData @param array<string, mixed> $verifiedMeta */
    private function applyVerifiedCostInvoiceMeta(
        AppTier $tier, string $method, string $module, array $respData, array $verifiedMeta,
    ): void {
        $createdId = (int) ($respData['id'] ?? 0);
        if ($method !== 'POST' || $module !== 'cost_invoices' || $createdId <= 0 || $verifiedMeta === []) {
            return;
        }
        (new SqlCostInvoiceImportPersistenceRepository($this->pdo, null, $tier->prefix()))
            ->applyVerifiedImportMetadata($createdId, $verifiedMeta);
    }

    /** @param array<string, mixed> $payload */
    private function dispatchMutation(
        AppTier $tier,
        string $method,
        string $endpoint,
        array $payload,
        string $idemKey,
    ): TierApiResponse {
        return match ($method) {
            'POST'   => $this->apiClient->post($tier, $endpoint, $payload, null, $idemKey),
            'PUT'    => $this->apiClient->put($tier, $endpoint, $payload, null, $idemKey),
            'DELETE' => $this->apiClient->delete($tier, $endpoint, null, $idemKey),
            default  => throw AiCopilotException::policyDenied('Unsupported mutation method.'),
        };
    }

    /**
     * @param list<string> $followUps
     * @return list<array<string, mixed>>
     */
    private function executeSelectedFollowUps(AppTier $tier, int $aiUserId, array $followUps, string $summary): array
    {
        if (!in_array('create_calendar_followup', $followUps, true) || $tier->hasCapability('cms')) {
            return [];
        }
        $startTs = strtotime('+1 day 09:00:00');
        $baseTs = $startTs !== false ? $startTs : time() + 86400;
        $calPayload = [
            'subject'    => 'Follow-up: ' . mb_substr($summary, 0, 80, 'UTF-8'),
            'start_date' => gmdate('Y-m-d H:i:s', $baseTs),
            'end_date'   => gmdate('Y-m-d H:i:s', $baseTs + 1800),
            'status'     => 'planned',
        ];
        $resp = AiExecutionAttributionContext::runWithAiCreator(
            $aiUserId,
            fn(): TierApiResponse => $this->apiClient->post($tier, '/api/v1/records/calendar', $calPayload)
        );

        return [['code' => 'create_calendar_followup', 'ok' => $resp->isSuccessful(), 'data' => $resp->data]];
    }

    private function assertProfileMfaIfRequired(PermissionContext $ctx, string $moduleName, string $method): void
    {
        $profileId = $ctx->actorProfileId ?? 0;
        if ($this->mfaProfileRepo === null || $profileId <= 0) {
            return;
        }
        $op = match ($method) {
            'POST' => 'create',
            'DELETE' => 'delete',
            default => 'edit',
        };
        if (!$this->mfaProfileRepo->requiresMfaForModuleOperation($profileId, $moduleName, $op)) {
            return;
        }
        $mfaVerified = $this->session !== null && (bool) $this->session->get('is_mfa_verified', false);
        $mfaTime = $this->session !== null ? (int) $this->session->get('mfa_verified_at', 0) : 0;
        if (!$mfaVerified || ($mfaTime > 0 && (time() - $mfaTime) > self::MFA_STEP_UP_WINDOW_SECONDS)) {
            throw AiCopilotException::policyDenied(
                'Multi-Factor Authentication (MFA) step-up verification is required by your profile for this change.',
                'MFA_STEP_UP_REQUIRED'
            );
        }
    }
}
