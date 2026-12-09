<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Application\Contract\CronActivityQueryServiceInterface;
use App\Core\Cron\Application\Contract\CronExecutionGatewayInterface;
use App\Core\Cron\Application\Dto\CronCleanupLogsDto;
use App\Core\Cron\Application\Dto\CronCleanupSessionsDto;
use App\Core\Cron\Application\Dto\CronLogExecutionDto;
use App\Core\Cron\Application\Dto\CronUnlockDto;
use App\Core\Cron\Application\Dto\CronUnlockTimeoutDto;
use App\Core\Cron\Application\Service\CronActivityQueryService;
use App\Core\Cron\Application\Service\CronTimeoutHandler;
use App\Core\Cron\Domain\Repository\CronRepositoryInterface;
use App\Core\Cron\Infrastructure\Repository\SqlCronRepository;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use PDO;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API Controller for System Cron Automation Engine.
 *
 * Exposes `/api/v1/cron/*` endpoints with centralized controller-level auth/CBAC (`cron_manager`),
 * Yiisoft Validator DTO hydration, and zero direct PDO coupling inside action handlers.
 *
 * @package App\Core\Cron\Presentation\Api
 */
final readonly class CronApiController implements CronExecutionGatewayInterface
{
    private const string JSON_CONTENT_TYPE = 'application/json';
    private const string CAP_CRON_MANAGER = 'cron_manager';

    private string $tablePrefix;
    private CronRepositoryInterface $repository;
    private CronActivityQueryServiceInterface $activityQueryService;
    private RequestValidationService $validationService;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        CronRepositoryInterface|PDO $repository,
        ?string $tablePrefix = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
        ?RequestValidationService $validationService = null,
        ?CronActivityQueryServiceInterface $activityQueryService = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
        $this->repository = $repository instanceof PDO
            ? new SqlCronRepository($repository, $this->tablePrefix)
            : $repository;
        $this->activityQueryService = $activityQueryService
            ?? new CronActivityQueryService($repository instanceof PDO ? $repository : null, $this->tablePrefix);
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /** Handles GET `/api/v1/cron/tasks` to list all active cron jobs. */
    public function tasks(
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $authError = $this->authorizeRequest($request, $context);
        if ($authError !== null) {
            return $authError;
        }

        return $this->jsonResponse([
            'status' => true,
            'data'   => $this->repository->listActiveTasks(),
        ]);
    }

    /** Handles POST `/api/v1/cron/lock/{id}` to acquire an atomic lock on a cron job. */
    public function lock(
        int $jobId,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $authError = $this->authorizeRequest($request, $context);
        if ($authError !== null) {
            return $authError;
        }

        try {
            $success = $this->repository->lockTask($jobId);
            $msg = $success
                ? sprintf('Job %d locked successfully.', $jobId)
                : sprintf('Failed to lock job %d.', $jobId);

            return $this->jsonResponse(['status' => $success, 'message' => $msg], $success ? 200 : 500);
        } catch (Exception $e) {
            error_log('[CronApiController] Failed to lock job: ' . $e->getMessage());

            return $this->jsonResponse(['status' => false, 'message' => 'Failed to lock job.'], 500);
        }
    }

    /** Handles POST `/api/v1/cron/unlock/{id}` to release lock and save execution status. */
    public function unlock(
        ServerRequestInterface $request,
        int $jobId,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $dto = $this->authorizeAndValidate($request, $context, CronUnlockDto::class);
        if ($dto instanceof ResponseInterface) {
            return $dto;
        }

        try {
            $ok = $this->repository->unlockTask($jobId, $dto->status, $dto->durationMs, $dto->nextRunAt);
            $msg = $ok ? sprintf('Job %d unlocked successfully.', $jobId) : sprintf('Failed to unlock job %d.', $jobId);

            return $this->jsonResponse(['status' => $ok, 'message' => $msg], $ok ? 200 : 500);
        } catch (Exception $e) {
            error_log('[CronApiController] Failed to unlock job: ' . $e->getMessage());

            return $this->jsonResponse(['status' => false, 'message' => 'Failed to unlock job.'], 500);
        }
    }

    /** Handles POST `/api/v1/cron/log` to insert a cron execution record. */
    public function log(
        ServerRequestInterface $request,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $dto = $this->authorizeAndValidate($request, $context, CronLogExecutionDto::class);
        if ($dto instanceof ResponseInterface) {
            return $dto;
        }

        try {
            $ok = $this->repository->logExecution(
                $dto->jobId,
                $dto->status,
                $dto->durationMs,
                $dto->memoryPeakBytes,
                $dto->outputLog,
                $dto->errorMessage
            );
            $msg = $ok ? 'Cron log saved successfully.' : 'Failed to save cron log.';

            return $this->jsonResponse(['status' => $ok, 'message' => $msg], $ok ? 200 : 500);
        } catch (Exception $e) {
            error_log('[CronApiController] Failed to save cron log: ' . $e->getMessage());

            return $this->jsonResponse(['status' => false, 'message' => 'Failed to save cron log.'], 500);
        }
    }

    /** Handles POST `/api/v1/cron/unlock-timeout/{id}` for timed-out jobs. */
    public function unlockTimeout(
        ServerRequestInterface $request,
        int $jobId,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $dto = $this->authorizeAndValidate($request, $context, CronUnlockTimeoutDto::class);
        if ($dto instanceof ResponseInterface) {
            return $dto;
        }

        try {
            $ok = CronTimeoutHandler::unlockViaRepository(
                $this->repository,
                $jobId,
                $dto->elapsed,
                $dto->timeoutSeconds
            );
            $msg = $ok ? sprintf('Timed-out job %d unlocked successfully.', $jobId) : 'Failed to handle timeout.';

            return $this->jsonResponse(['status' => $ok, 'message' => $msg], $ok ? 200 : 500);
        } catch (Exception $e) {
            error_log('[CronApiController] Failed to handle timeout: ' . $e->getMessage());

            return $this->jsonResponse(['status' => false, 'message' => 'Failed to handle timeout.'], 500);
        }
    }

    /** Handles POST `/api/v1/cron/tasks/cleanup-sessions`. */
    public function cleanupSessions(
        ServerRequestInterface $request,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $dto = $this->authorizeAndValidate($request, $context, CronCleanupSessionsDto::class);
        if ($dto instanceof ResponseInterface) {
            return $dto;
        }

        try {
            $deleted = $this->repository->cleanupExpiredSessions($dto->lifetimeSeconds);
            $msg = sprintf('Cleaned up %d expired user session(s) (Lifetime: %ds).', $deleted, $dto->lifetimeSeconds);

            return $this->jsonResponse(['status' => true, 'deleted_count' => $deleted, 'message' => $msg]);
        } catch (Exception $e) {
            error_log('[CronApiController] Failed to cleanup sessions: ' . $e->getMessage());

            return $this->jsonResponse(['status' => false, 'message' => 'Failed to cleanup sessions.'], 500);
        }
    }

    /** Handles POST `/api/v1/cron/tasks/cleanup-logs`. */
    public function cleanupLogs(
        ServerRequestInterface $request,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $dto = $this->authorizeAndValidate($request, $context, CronCleanupLogsDto::class);
        if ($dto instanceof ResponseInterface) {
            return $dto;
        }

        try {
            $deleted = $this->repository->cleanupLogs($dto->retentionDays);
            $msg = sprintf(
                'Cleaned up %d old cron execution log(s) older than %d day(s).',
                $deleted,
                $dto->retentionDays
            );

            return $this->jsonResponse(['status' => true, 'deleted_count' => $deleted, 'message' => $msg]);
        } catch (Exception $e) {
            error_log('[CronApiController] Failed to cleanup cron logs: ' . $e->getMessage());

            return $this->jsonResponse(['status' => false, 'message' => 'Failed to cleanup cron logs.'], 500);
        }
    }

    /** Handles GET `/api/v1/cron/{id}/activity` for performance metrics and chart series. */
    public function activity(
        int|ServerRequestInterface $jobId,
        ServerRequestInterface|int|null $request = null,
        ?int $id = null,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        if ($jobId instanceof ServerRequestInterface) {
            $req = $jobId;
            $targetId = $request !== null && is_numeric($request) ? (int) $request : ($id ?? 0);
        } else {
            $targetId = $jobId;
            $req = $request instanceof ServerRequestInterface ? $request : null;
        }

        $authError = $this->authorizeRequest($req, $context);
        if ($authError !== null) {
            return $authError;
        }

        $params = $req?->getQueryParams() ?? [];
        $range = isset($params['range']) && is_string($params['range']) ? $params['range'] : '24h';
        $chartType = isset($params['chart_type']) && is_string($params['chart_type']) ? $params['chart_type'] : 'bar';

        return $this->jsonResponse([
            'status' => true,
            'data'   => $this->activityQueryService->getActivityPayload($targetId, $range, $chartType),
        ]);
    }

    private function authorizeRequest(
        ?ServerRequestInterface $request,
        ?PermissionContext $context,
    ): ?ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonResponse([
                'status'  => false,
                'message' => 'Authentication required.',
            ], 401);
        }

        $isLocalCliRunner = PHP_SAPI === 'cli' && $request?->getAttribute('cron_local_subrequest') === true;
        if (
            !$isLocalCliRunner
            && ($this->permissionGuard === null || !$this->permissionGuard->canTool($ctx, self::CAP_CRON_MANAGER))
        ) {
            return $this->jsonResponse([
                'status'  => false,
                'message' => 'Access denied: cron_manager capability required.',
            ], 403);
        }

        return null;
    }

    private function resolveContext(
        ?ServerRequestInterface $request,
        ?PermissionContext $context,
    ): ?PermissionContext {
        if ($context !== null) {
            return $context;
        }

        $attrCtx = $request?->getAttribute('permission_context');
        if ($attrCtx instanceof PermissionContext) {
            return $attrCtx;
        }

        return ($this->contextFactory !== null && $request !== null)
            ? $this->contextFactory->createFromRequest($request)
            : null;
    }

    /**
     * @template T of object
     * @param class-string<T> $dtoClass
     * @return T|ResponseInterface
     */
    private function authorizeAndValidate(
        ServerRequestInterface $request,
        ?PermissionContext $context,
        string $dtoClass
    ): object {
        $authError = $this->authorizeRequest($request, $context);
        if ($authError !== null) {
            return $authError;
        }

        $validation = $this->validationService->validateRequest($request, $dtoClass);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof $dtoClass) {
            return $this->jsonResponse([
                'status'  => false,
                'message' => 'Validation failed.',
                'errors'  => $validation->getErrors(),
            ], 422);
        }

        return $dto;
    }

    /** @param array<string, mixed> $data */
    private function jsonResponse(array $data, int $statusCode = 200): ResponseInterface
    {
        $isSuccess = isset($data['status']) ? (bool) $data['status'] : ($statusCode >= 200 && $statusCode < 300);
        $envelope = array_merge([
            'success' => $isSuccess,
            'status'  => $isSuccess,
            'data'    => $data['data'] ?? [],
        ], $data);
        $envelope['success'] = $isSuccess;

        $response = $this->responseFactory->createResponse($statusCode)
            ->withHeader('Content-Type', self::JSON_CONTENT_TYPE);
        $json = json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $response->getBody()->write($json);

        return $response;
    }
}
