<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\SyncApiExecutionService;
use App\Core\Sync\Presentation\Api\Dto\SyncRecordRequestDto;
use App\Core\Sync\Presentation\Api\Dto\SyncRetryRequestDto;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API Controller for Synchronization Operations.
 *
 * Delegates scoped cluster-peer relay authorization (`cluster:sync`), persistent HMAC nonce verification,
 * and fail-closed CBAC administrative guards to `SyncApiRequestAuthorizer` while delegating all sync and
 * audit operations to `SyncApiExecutionService`.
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
        private SyncApiExecutionService $executionService,
        private ResponseFactoryInterface $responseFactory,
        ?RequestValidationService $validationService = null,
        ?SyncApiRequestAuthorizer $authorizer = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->authorizer = $authorizer ?? new SyncApiRequestAuthorizer(
            $this->responseFactory,
            profileRepo: $this->executionService->getProfileRepository()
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

        return $denied ?? $this->buildSyncOutcomeResponse(
            $this->executionService->dispatchRecordSync(
                $dto->sourceTier,
                $dto->module,
                $dto->recordId,
                $dto->profileId,
                $dto->operation,
                $request
            )
        );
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
            : $this->buildSyncOutcomeResponse($this->executionService->retrySync($dto->auditId, $request));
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

        return $this->jsonSuccess(
            $this->responseFactory,
            ['events' => $this->executionService->listRecentEvents($limit)]
        );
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
}
