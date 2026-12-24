<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Application\DTO\AiChatSendPromptDto;
use App\Core\Assistant\Application\DTO\AiProposalDecisionDto;
use App\Core\Assistant\Application\DTO\AiSchemaUpdateDto;
use App\Core\Assistant\Application\DTO\AiUserProvisionDto;
use App\Core\Assistant\Application\Security\AiChatAvailabilityGate;
use App\Core\Assistant\Application\Service\AiAdminManagementService;
use App\Core\Assistant\Application\Service\AiChatOrchestratorService;
use App\Core\Assistant\Application\Service\AiProposalConfirmationService;
use App\Core\Assistant\Application\Service\AiRuntimeLimitsConfig;
use App\Core\Assistant\Application\Service\RemoteTierAiAdminProxyService;
use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Assistant\Domain\Model\AvailableAiAssistantDto;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\StepUp\Middleware\SudoModeMiddleware;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Closure;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Pure Presentation REST API controller for Multi-Model AI Copilot across all tiers (`$currentTier`).
 *
 * @package App\Core\Assistant\Presentation\Api
 */
final readonly class AiCopilotApiController
{
    use ApiResponseTrait;

    private const string ERR_VALIDATION = 'Validation failed.';

    public function __construct(
        private AiChatAvailabilityGate $availabilityGate,
        private AiChatOrchestratorService $orchestrator,
        private AiProposalConfirmationService $confirmationService,
        private AiAdminManagementService $adminService,
        private AiRuntimeLimitsConfig $limitsConfig,
        private PermissionGuard $permissionGuard,
        private ResponseFactoryInterface $factory,
        private RequestValidationService $validator = new RequestValidationService(),
        private ?SudoModeMiddleware $sudoMiddleware = null,
        private ?AiSpeechApiController $speechController = null,
        private RemoteTierAiAdminProxyService $remoteAdminProxy = new RemoteTierAiAdminProxyService(),
    ) {
    }

    public function transcribeSpeech(ServerRequestInterface $req, PermissionContext $ctx): ResponseInterface
    {
        return $this->speechController !== null
            ? $this->speechController->transcribe($req, $ctx)
            : $this->jsonError($this->factory, 'Speech transcription service is unavailable.', 503);
    }

    public function listAssistants(ServerRequestInterface $req, PermissionContext $ctx): ResponseInterface
    {
        if (!$ctx->isAuthenticated()) {
            return $this->jsonError($this->factory, 'Authentication is required.', 401);
        }
        $tier = $this->resolveCurrentTier($req, $ctx);
        $assistants = array_map(
            static fn(AvailableAiAssistantDto $a): array => $a->toArray(),
            $this->availabilityGate->listAvailableAssistants($tier, $ctx)
        );

        return $this->buildJsonResponse($this->factory, [
            'success' => true,
            'data'    => [
                'tier' => $tier->value, 'available' => $assistants !== [],
                'assistants' => $assistants, 'limits' => $this->limitsConfig->snapshot($tier),
            ],
        ]);
    }

    public function listThreads(ServerRequestInterface $req, PermissionContext $ctx): ResponseInterface
    {
        return $this->runSafely(function () use ($req, $ctx): ResponseInterface {
            $tier = $this->resolveCurrentTier($req, $ctx);
            $this->availabilityGate->assertAssistantAuthorized($tier, $ctx);
            $query = $req->getQueryParams();
            $aiUserId = isset($query['ai_user_id']) && is_numeric($query['ai_user_id'])
                ? (int) $query['ai_user_id']
                : null;

            return $this->buildJsonResponse($this->factory, [
                'success' => true,
                'data'    => ['items' => $this->adminService->listUserThreads($tier, $ctx->actorUserId, $aiUserId)],
            ]);
        });
    }

    public function getThread(ServerRequestInterface $req, PermissionContext $ctx, string $uuid): ResponseInterface
    {
        return $this->runSafely(function () use ($req, $ctx, $uuid): ResponseInterface {
            $tier = $this->resolveCurrentTier($req, $ctx);
            $this->availabilityGate->assertAssistantAuthorized($tier, $ctx);
            $thread = $this->adminService->getUserThread($tier, $uuid, $ctx->actorUserId);
            if ($thread === null) {
                return $this->jsonError($this->factory, 'Conversation thread not found.', 404);
            }

            return $this->buildJsonResponse($this->factory, ['success' => true, 'data' => $thread]);
        });
    }

    public function archiveThread(ServerRequestInterface $req, PermissionContext $ctx, string $uuid): ResponseInterface
    {
        return $this->runSafely(function () use ($req, $ctx, $uuid): ResponseInterface {
            $tier = $this->resolveCurrentTier($req, $ctx);
            $this->availabilityGate->assertAssistantAuthorized($tier, $ctx);
            $deleted = $this->adminService->archiveUserThread($tier, $uuid, $ctx->actorUserId);
            if (!$deleted) {
                return $this->jsonError($this->factory, 'Conversation thread not found.', 404);
            }

            return $this->buildJsonResponse($this->factory, ['success' => true, 'data' => ['archived' => true]]);
        });
    }

    public function sendMessage(ServerRequestInterface $req, PermissionContext $ctx): ResponseInterface
    {
        $v = $this->validator->validateRequest($req, AiChatSendPromptDto::class);
        if (!$v->isValid() || !$v->getDto() instanceof AiChatSendPromptDto) {
            $err = ['success' => false, 'error' => self::ERR_VALIDATION, 'errors' => $v->getErrors()];
            return $this->buildJsonResponse($this->factory, $err, 422);
        }
        /** @var AiChatSendPromptDto $dto */
        $dto = $v->getDto();

        return $this->runSafely(function () use ($req, $ctx, $dto): ResponseInterface {
            $tier = $this->resolveCurrentTier($req, $ctx);
            $pageCtx = [
                'module' => $dto->contextModule, 'record_id' => $dto->contextRecordId,
                'open_form_module' => $dto->openFormModule, 'open_form_mode' => $dto->openFormMode,
                'open_form_record_id' => $dto->openFormRecordId, 'open_form_values' => $dto->openFormValues,
                'external_clip' => $dto->externalClip, 'external_clip_url' => $dto->externalClipUrl,
                'attachments' => $dto->attachments, 'request_id' => $req->getHeaderLine('X-Request-ID'),
            ];
            $result = $this->orchestrator->handleUserPrompt(
                $tier, $ctx, $dto->prompt, $dto->aiUserId, $dto->threadUuid, $pageCtx, $dto->locale
            );
            return $this->buildJsonResponse($this->factory, ['success' => true, 'data' => $result]);
        });
    }

    public function confirmProposal(
        ServerRequestInterface $req,
        PermissionContext $ctx,
        string $token,
    ): ResponseInterface {
        $validation = $this->validator->validateRequest($req, AiProposalDecisionDto::class);
        /** @var AiProposalDecisionDto $dto */
        $dto = $validation->getDto() instanceof AiProposalDecisionDto
            ? $validation->getDto()
            : new AiProposalDecisionDto();
        return $this->runSafely(function () use ($req, $ctx, $token, $dto): ResponseInterface {
            $tier = $this->resolveCurrentTier($req, $ctx);
            $res = $this->confirmationService->confirmProposal(
                $tier, $ctx, $token, $dto->normalizedFollowUps(), $dto->secondStepConfirmed,
                $req->getHeaderLine('X-Request-ID')
            );
            return $this->buildJsonResponse($this->factory, ['success' => true, 'data' => $res]);
        });
    }

    public function rejectProposal(
        ServerRequestInterface $req,
        PermissionContext $ctx,
        string $token,
    ): ResponseInterface {
        return $this->runSafely(function () use ($req, $ctx, $token): ResponseInterface {
            $tier = $this->resolveCurrentTier($req, $ctx);
            if (!$this->confirmationService->rejectProposal($tier, $ctx, $token)) {
                return $this->jsonError($this->factory, 'Pending proposal not found.', 404);
            }
            return $this->buildJsonResponse($this->factory, ['success' => true, 'data' => ['status' => 'rejected']]);
        });
    }

    public function testIntegration(ServerRequestInterface $req, PermissionContext $ctx, int $id): ResponseInterface
    {
        if (!$this->canAdministerIntegrations($ctx)) {
            return $this->jsonError($this->factory, 'Access denied to test AI Integrations.', 403);
        }

        return $this->runSafely(fn(): ResponseInterface => $this->remoteAdminProxy->executeOrProxy(
            $req, $ctx, 'POST', "/api/v1/integrations/{$id}/ai-test",
            fn(AppTier $t): ResponseInterface => $this->buildJsonResponse(
                $this->factory, ['success' => true, 'data' => $this->adminService->testIntegration($t, $id)]
            )
        ));
    }

    public function discoverModels(ServerRequestInterface $req, PermissionContext $ctx, int $id): ResponseInterface
    {
        if (!$this->canAdministerIntegrations($ctx)) {
            return $this->jsonError($this->factory, 'Access denied to query AI models.', 403);
        }

        return $this->runSafely(fn(): ResponseInterface => $this->remoteAdminProxy->executeOrProxy(
            $req, $ctx, 'GET', "/api/v1/integrations/{$id}/ai-models",
            fn(AppTier $t): ResponseInterface => $this->buildJsonResponse($this->factory, [
                'success' => true,
                'data'    => ['models' => $this->adminService->discoverModels($t, $id)],
            ])
        ));
    }

    public function provisionAiUser(ServerRequestInterface $req, PermissionContext $ctx, int $id): ResponseInterface
    {
        if (!$this->canManageAiSchema($ctx)) {
            return $this->jsonError($this->factory, 'Access denied to provision AI system users.', 403);
        }

        return $this->withSudoStepUp($req, function () use ($req, $ctx, $id): ResponseInterface {
            $v = $this->validator->validateRequest($req, AiUserProvisionDto::class);
            if (!$v->isValid() || !$v->getDto() instanceof AiUserProvisionDto) {
                $err = ['success' => false, 'error' => self::ERR_VALIDATION, 'errors' => $v->getErrors()];
                return $this->buildJsonResponse($this->factory, $err, 422);
            }
            /** @var AiUserProvisionDto $dto */
            $dto = $v->getDto();

            return $this->runSafely(fn(): ResponseInterface => $this->remoteAdminProxy->executeOrProxy(
                $req, $ctx, 'POST', "/api/v1/integrations/{$id}/ai-user",
                fn(AppTier $t): ResponseInterface => $this->buildJsonResponse($this->factory, [
                    'success' => true,
                    'data'    => $this->adminService->provisionAiUser($t, $id, $dto, $ctx->actorUserId, $ctx),
                ], 201),
                RemoteTierAiAdminProxyService::serializeProvisionPayload($dto),
                fn(AppTier $t) => RemoteTierAiAdminProxyService::assertProvisionCeiling(
                    $this->permissionGuard, $t, $ctx, $dto
                )
            ));
        });
    }

    public function inspectSchema(ServerRequestInterface $req, PermissionContext $ctx, int $id): ResponseInterface
    {
        if (!$this->canAdministerIntegrations($ctx)) {
            return $this->jsonError($this->factory, 'Access denied to inspect AI Schema.', 403);
        }

        return $this->runSafely(fn(): ResponseInterface => $this->remoteAdminProxy->executeOrProxy(
            $req, $ctx, 'GET', "/api/v1/integrations/{$id}/ai-schema",
            fn(AppTier $t): ResponseInterface => $this->buildJsonResponse(
                $this->factory, ['success' => true, 'data' => $this->adminService->inspectSchema($t, $id)]
            )
        ));
    }

    public function updateSchema(ServerRequestInterface $req, PermissionContext $ctx, int $id): ResponseInterface
    {
        if (!$this->canManageAiSchema($ctx)) {
            return $this->jsonError($this->factory, 'Access denied to modify AI Schema guardrails.', 403);
        }

        return $this->withSudoStepUp($req, function () use ($req, $ctx, $id): ResponseInterface {
            $v = $this->validator->validateRequest($req, AiSchemaUpdateDto::class);
            if (!$v->isValid() || !$v->getDto() instanceof AiSchemaUpdateDto) {
                $err = ['success' => false, 'error' => self::ERR_VALIDATION, 'errors' => $v->getErrors()];
                return $this->buildJsonResponse($this->factory, $err, 422);
            }
            /** @var AiSchemaUpdateDto $dto */
            $dto = $v->getDto();

            return $this->runSafely(fn(): ResponseInterface => $this->remoteAdminProxy->executeOrProxy(
                $req, $ctx, 'PUT', "/api/v1/integrations/{$id}/ai-schema",
                fn(AppTier $t): ResponseInterface => $this->buildJsonResponse(
                    $this->factory, ['success' => true, 'data' => $this->adminService->updateSchema($t, $id, $dto)]
                ),
                RemoteTierAiAdminProxyService::serializeSchemaPayload($dto)
            ));
        });
    }

    public function getLogPayload(ServerRequestInterface $req, PermissionContext $ctx, int $id): ResponseInterface
    {
        if (
            !$ctx->isAuthenticated()
            || (!$this->permissionGuard->canView($ctx, 'logs_ai_chat')
                && !$this->permissionGuard->canTool($ctx, 'system_audit'))
        ) {
            return $this->jsonError($this->factory, 'Access denied to AI Chat audit logs.', 403);
        }

        return $this->remoteAdminProxy->executeOrProxy(
            $req, $ctx, 'GET', "/api/v1/logs/ai-chat/{$id}/payload",
            function (AppTier $tier) use ($id): ResponseInterface {
                $detail = $this->adminService->getAuditLogDetail($tier, $id);

                return $detail === null
                    ? $this->jsonError($this->factory, 'AI Chat log entry not found.', 404)
                    : $this->buildJsonResponse($this->factory, ['success' => true, 'data' => $detail]);
            }
        );
    }

    private function canAdministerIntegrations(PermissionContext $ctx): bool
    {
        return $ctx->isAuthenticated()
            && ($this->permissionGuard->canView($ctx, 'integrations')
                || $this->permissionGuard->canAction($ctx, 'manage_ai_schema', 'integrations'));
    }

    private function canManageAiSchema(PermissionContext $ctx): bool
    {
        return $ctx->isAuthenticated()
            && ($this->permissionGuard->canAction($ctx, 'manage_ai_schema', 'integrations')
                || $this->permissionGuard->canAction($ctx, 'edit', 'integrations'));
    }

    private function resolveCurrentTier(ServerRequestInterface $req, PermissionContext $ctx): AppTier
    {
        return $this->remoteAdminProxy->resolveCurrentTier($req, $ctx);
    }

    /**
     * @param Closure(): ResponseInterface $action
     */
    private function withSudoStepUp(ServerRequestInterface $req, Closure $action): ResponseInterface
    {
        if ($this->sudoMiddleware === null) {
            return $action();
        }
        $handler = new class($action) implements RequestHandlerInterface {
            public function __construct(private readonly Closure $cb)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                unset($request);

                return ($this->cb)();
            }
        };

        return $this->sudoMiddleware->process($req, $handler);
    }

    /**
     * @param Closure(): ResponseInterface $callback
     */
    private function runSafely(Closure $callback): ResponseInterface
    {
        try {
            return $callback();
        } catch (AiCopilotException $e) {
            return $this->buildJsonResponse($this->factory, [
                'success'    => false,
                'error'      => $e->getMessage(),
                'error_code' => $e->errorCode,
            ], $e->httpStatus);
        }
    }
}
