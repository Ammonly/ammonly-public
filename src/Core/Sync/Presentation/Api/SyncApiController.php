<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Security\Cryptography\NonceCacheInterface;
use App\Core\Sync\Application\Service\ShopOrderCrmSyncService;
use App\Core\Sync\Application\Service\SyncExecutionContext;
use App\Core\Sync\Application\Service\SyncHandlerRegistry;
use App\Core\Sync\Application\Service\SyncOrchestratorServiceInterface;
use App\Core\Sync\Application\Service\WorkflowNewsletterSyncService;
use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncProfileRepositoryInterface;
use App\Core\Sync\Presentation\Api\Dto\SyncRecordRequestDto;
use App\Core\Sync\Presentation\Api\Dto\SyncRetryRequestDto;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API Controller for Synchronization Operations.
 *
 * Delegates scoped cluster-peer relay authorization (`cluster:sync`), persistent HMAC nonce verification,
 * and fail-closed CBAC administrative guards to `SyncApiRequestAuthorizer`.
 *
 * @package App\Core\Sync\Presentation\Api
 */
final readonly class SyncApiController
{
    use ApiResponseTrait;

    private const string ERR_UNAUTHENTICATED = 'Authentication required for synchronization API.';

    private RequestValidationService $validationService;
    private SyncApiRequestAuthorizer $authorizer;

    public function __construct(
        private SyncOrchestratorServiceInterface $orchestrator,
        private SyncAuditRepositoryInterface $auditRepo,
        private ResponseFactoryInterface $responseFactory,
        ?RequestValidationService $validationService = null,
        private ?ShopOrderCrmSyncService $shopOrderSync = null,
        ?PermissionGuard $permissionGuard = null,
        ?PermissionContextFactory $contextFactory = null,
        private ?WorkflowNewsletterSyncService $newsletterSync = null,
        ?SyncProfileRepositoryInterface $profileRepo = null,
        private ?SyncHandlerRegistry $handlerRegistry = null,
        ?ClusterPeerKeyStore $peerKeyStore = null,
        ?NonceCacheInterface $nonceCache = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->authorizer = new SyncApiRequestAuthorizer(
            $this->responseFactory,
            $permissionGuard,
            $contextFactory,
            $profileRepo,
            $peerKeyStore,
            $nonceCache
        );
    }

    /**
     * Executes programmatic synchronization for single record.
     */
    public function actionSyncRecord(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->authorizer->hasAuthType($request)) {
            return $this->jsonError($this->responseFactory, self::ERR_UNAUTHENTICATED, 401);
        }

        $valResult = $this->validationService->validateRequest($request, SyncRecordRequestDto::class);
        if (!$valResult->isValid) {
            return $this->jsonValidation($this->responseFactory, $valResult->errors);
        }

        /** @var SyncRecordRequestDto $dto */
        $dto = $valResult->dto;
        $denied = $this->authorizer->authorize($request, true, true, $dto);

        return $denied ?? $this->dispatchRecordSync($dto, $request);
    }

    /**
     * Retries a previously failed synchronization request.
     */
    public function actionRetry(string $auditId, ?ServerRequestInterface $request = null): ResponseInterface
    {
        $denied = $request === null
            ? $this->jsonError($this->responseFactory, self::ERR_UNAUTHENTICATED, 401)
            : $this->authorizer->authorize($request, false, true);
        if ($denied !== null) {
            return $denied;
        }

        if ($request === null || !ctype_digit($auditId)) {
            return $this->jsonValidation(
                $this->responseFactory,
                ['auditId' => ['Audit ID must be a positive integer.']]
            );
        }

        $dto = new SyncRetryRequestDto((int) $auditId);
        $valResult = $this->validationService->validateDto($dto);

        return !$valResult->isValid
            ? $this->jsonValidation($this->responseFactory, $valResult->errors)
            : $this->executeRetry($dto->auditId, $request);
    }

    /**
     * Returns recent audit stream entries.
     */
    public function actionRecentEvents(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizer->authorize($request, false, false);
        if ($denied !== null) {
            return $denied;
        }

        $params = $request->getQueryParams();
        $limitParam = $params['limit'] ?? null;
        $limit = is_numeric($limitParam) ? max(1, min((int) $limitParam, 100)) : 50;

        $events = $this->auditRepo->findRecentEvents($limit);

        return $this->jsonSuccess($this->responseFactory, ['events' => $events]);
    }

    private function dispatchRecordSync(SyncRecordRequestDto $dto, ServerRequestInterface $request): ResponseInterface
    {
        if (
            $this->handlerRegistry !== null
            && $this->handlerRegistry->hasSpecializedHandler($dto->sourceTier, $dto->module, $dto->operation)
        ) {
            $result = SyncExecutionContext::run(
                fn(): array => $this->handlerRegistry->syncRecord(
                    $dto->sourceTier,
                    $dto->module,
                    $dto->recordId,
                    $dto->profileId,
                    $dto->operation
                ),
                $request
            );
        } elseif ($this->newsletterSync !== null && $this->isNewsletterSyncRequest($dto)) {
            $result = SyncExecutionContext::run(fn(): array => $this->executeNewsletterSync($dto), $request);
        } elseif ($this->shopOrderSync !== null && $this->isShopOrderSyncRequest($dto)) {
            $result = SyncExecutionContext::run(fn(): array => $this->executeShopOrderSync($dto), $request);
        } else {
            $result = SyncExecutionContext::run(
                fn(): array => $this->orchestrator->syncRecord(
                    $dto->sourceTier,
                    $dto->module,
                    $dto->recordId,
                    $dto->profileId,
                    $dto->operation
                ),
                $request
            );
        }

        return $this->buildSyncOutcomeResponse($result);
    }

    private function executeRetry(int $auditId, ServerRequestInterface $request): ResponseInterface
    {
        $result = SyncExecutionContext::run(
            fn(): array => $this->orchestrator->retrySync($auditId),
            $request
        );

        return $this->buildSyncOutcomeResponse($result);
    }

    /** @param array<string, mixed> $result */
    private function buildSyncOutcomeResponse(array $result): ResponseInterface
    {
        $status = (string) ($result['status'] ?? '');
        $statusCode = match ($status) {
            'failed'   => 500,
            'conflict' => 409,
            default    => 200,
        };
        if ($statusCode >= 400) {
            $rawError = $result['error'] ?? ($result['message'] ?? null);
            $defaultMessage = $statusCode === 409 ? 'Synchronization conflict.' : 'Synchronization failed.';
            $errorMessage = is_string($rawError) && trim($rawError) !== '' ? trim($rawError) : $defaultMessage;

            return $this->jsonError($this->responseFactory, $errorMessage, $statusCode, $result);
        }

        return $this->jsonSuccess($this->responseFactory, $result, $statusCode);
    }

    private function isNewsletterSyncRequest(SyncRecordRequestDto $dto): bool
    {
        return $dto->module === 'shop_newsletter'
            || ($dto->sourceTier === 'crm' && $dto->module === 'newsletter');
    }

    /** @return array<string, mixed> */
    private function executeNewsletterSync(SyncRecordRequestDto $dto): array
    {
        if ($dto->sourceTier === 'shop' || $dto->module === 'shop_newsletter') {
            $crmId = $this->newsletterSync?->syncShopSubscriptionToCrm($dto->recordId);

            return $crmId !== null && $crmId > 0
                ? ['status' => 'success', 'target_record_id' => $crmId]
                : ['status' => 'failed', 'error' => 'Shop newsletter subscription could not be synchronized to CRM.'];
        }

        $updated = (bool) $this->newsletterSync?->syncCrmRecordToShop($dto->recordId, $dto->operation);

        return ['status' => 'success', 'updated' => $updated];
    }

    private function isShopOrderSyncRequest(SyncRecordRequestDto $dto): bool
    {
        return $dto->module === 'shop_orders'
            || ($dto->sourceTier === 'shop' && $dto->module === 'orders')
            || ($dto->sourceTier === 'crm' && $dto->module === 'orders');
    }

    /** @return array<string, mixed> */
    private function executeShopOrderSync(SyncRecordRequestDto $dto): array
    {
        if ($dto->sourceTier === 'shop' || $dto->module === 'shop_orders') {
            $crmId = $this->shopOrderSync?->syncShopOrderToCrm($dto->recordId);

            return $crmId !== null && $crmId > 0
                ? ['status' => 'success', 'target_record_id' => $crmId]
                : ['status' => 'failed', 'error' => 'Shop order could not be synchronized to CRM.'];
        }

        $override = $dto->operation === 'delete' ? 'cancelled' : null;
        $updated = (bool) $this->shopOrderSync?->syncCrmOrderStatusToShop($dto->recordId, $override);

        return ['status' => 'success', 'updated' => $updated];
    }
}
