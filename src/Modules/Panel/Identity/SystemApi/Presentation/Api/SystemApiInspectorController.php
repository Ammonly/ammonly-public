<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\SystemApi\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Compiler\ActorApiCompilerService;
use App\Core\Api\Application\Compiler\ApiManifestInvalidationService;
use App\Core\Api\Application\Compiler\OpenApiSpecFilterService;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\StepUp\Exception\MfaStepUpRequiredException;
use App\Core\Security\StepUp\Http\MfaStepUpResponseBuilder;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\SystemApi\Application\DTO\SystemApiAccountInputDto;
use App\Modules\Panel\Identity\SystemApi\Application\Service\ApiAccountProvisioningService;
use App\Modules\Panel\Identity\SystemApi\Application\Service\SystemApiManagementApplicationService;
use App\Modules\Panel\Identity\SystemApi\Domain\Exception\ApiAccountProvisioningException;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Panel Control-Plane REST Controller for Module `system_api` (`#295`, `/system/api`).
 *
 * Manages per-tier API accounts, one-time secret rotation, live Actor API Endpoint
 * inspection, personalized `openapi.json` export, and manual manifest recompilation.
 *
 * @package App\Modules\Panel\Identity\SystemApi\Presentation\Api
 */
final readonly class SystemApiInspectorController
{
    use ApiResponseTrait;

    private const string MODULE_NAME = 'system_api';
    private const string ERR_ACCESS_DENIED = 'Access denied to system_api.';
    private const string ERR_EDIT_REQUIRED = 'Edit permission required on system_api.';
    private const string ERR_NOT_FOUND = 'API account not found.';
    private const string ERR_CEILING_PREFIX = 'Privilege ceiling';

    private SystemApiManagementApplicationService $managementService;

    /**
     * @param SystemApiManagementApplicationService|object $accountRepo
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        object $accountRepo,
        private ApiAccountProvisioningService $provisioningService,
        private ActorApiCompilerService $actorCompiler,
        private ApiManifestInvalidationService $invalidationService,
        private OpenApiSpecFilterService $openApiFilter = new OpenApiSpecFilterService(),
        private ?PermissionGuard $permissionGuard = null,
        private RequestValidationService $validationService = new RequestValidationService(),
    ) {
        $this->managementService = SystemApiManagementApplicationService::fromControllerArgs($accountRepo);
    }

    /** Lists all API accounts on the requested tier (`GET /api/v1/system/api-accounts`). */
    public function listAccounts(
        ServerRequestInterface $request, PermissionContext $ctx, ?AppTier $tier = null,
    ): ResponseInterface {
        if (!$this->canViewPanel($ctx)) {
            return $this->jsonError($this->responseFactory, self::ERR_ACCESS_DENIED, 403);
        }
        $targetTier = $tier ?? $this->resolveTargetTier($request);

        return $this->jsonSuccess($this->responseFactory, [
            'tier'     => $targetTier->value,
            'accounts' => $this->managementService->listByTier($targetTier->tierId()),
        ]);
    }

    /** Provisions a new external API account and returns its raw key/secret strictly once. */
    public function provisionAccount(
        ServerRequestInterface $request, PermissionContext $ctx, ?AppTier $tier = null,
    ): ResponseInterface {
        if (!$this->canActionPanel($ctx, 'create')) {
            return $this->jsonError($this->responseFactory, 'Create permission required on system_api.', 403);
        }

        $targetTier = $tier ?? $this->resolveTargetTier($request);
        $val = $this->validationService->validateRequest($request, SystemApiAccountInputDto::class);
        $inputDto = $val->dto instanceof SystemApiAccountInputDto ? $val->dto : new SystemApiAccountInputDto();

        try {
            $dto = $this->managementService->hydrateProvisionDto($targetTier, $inputDto->toBodyArray());
            $result = $this->provisioningService->provisionAccount(
                $dto,
                $ctx->getAuditActorUserId(),
                $ctx->requestId,
                $ctx
            );
            $this->invalidationService->invalidateActorsForTier($targetTier);
            $response = $this->jsonSuccess($this->responseFactory, $result->toOneTimeDisplayArray(), 201);
        } catch (MfaStepUpRequiredException $e) {
            $response = MfaStepUpResponseBuilder::buildFromException($this->responseFactory, $e, $request);
        } catch (ApiAccountProvisioningException $e) {
            $response = $this->buildProvisioningErrorResponse($e);
        }

        return $response;
    }

    /** Rotates API key and optional client secret (`POST /api/v1/system/api-accounts/{id}/rotate-secret`). */
    public function rotateSecret(
        ServerRequestInterface $request, int $accountId, PermissionContext $ctx, ?AppTier $tier = null,
    ): ResponseInterface {
        if (!$this->canActionPanel($ctx, 'edit')) {
            return $this->jsonError($this->responseFactory, self::ERR_EDIT_REQUIRED, 403);
        }

        $targetTier = $tier ?? $this->resolveTargetTier($request);
        $val = $this->validationService->validateRequest($request, SystemApiAccountInputDto::class);
        $inputDto = $val->dto instanceof SystemApiAccountInputDto ? $val->dto : new SystemApiAccountInputDto();

        try {
            $result = $this->provisioningService->rotateCredentials(
                $targetTier->tierId(),
                $accountId,
                $inputDto->rotateClientSecret,
                $ctx->getAuditActorUserId(),
                $ctx->requestId,
                $inputDto->secretMode,
                $ctx
            );
            $this->invalidationService->invalidateActorsForTier($targetTier);
            $response = $this->jsonSuccess($this->responseFactory, $result->toOneTimeDisplayArray());
        } catch (MfaStepUpRequiredException $e) {
            $response = MfaStepUpResponseBuilder::buildFromException($this->responseFactory, $e, $request);
        } catch (ApiAccountProvisioningException $e) {
            $response = $this->buildProvisioningErrorResponse($e);
        }

        return $response;
    }

    /** Soft-deletes (`special_access = 3`) a non-built-in API account (`DELETE /api/v1/system/api-accounts/{id}`). */
    public function deleteAccount(
        ServerRequestInterface $request, int $accountId, PermissionContext $ctx, ?AppTier $tier = null,
    ): ResponseInterface {
        if (!$this->canActionPanel($ctx, 'delete')) {
            return $this->jsonError($this->responseFactory, 'Delete permission required on system_api.', 403);
        }
        $targetTier = $tier ?? $this->resolveTargetTier($request);
        $existing = $this->managementService->findAccountById($targetTier->tierId(), $accountId);
        if ($existing === null || !empty($existing['is_system_account'])) {
            return $existing === null
                ? $this->jsonError($this->responseFactory, self::ERR_NOT_FOUND, 404)
                : $this->jsonError($this->responseFactory, 'Built-in system API accounts cannot be deleted.', 422);
        }

        try {
            $dto = $this->managementService->hydrateProvisionDto(
                $targetTier,
                array_merge($existing, ['special_access' => 3])
            );
            $this->provisioningService->updateAccountBindings(
                $accountId,
                $dto,
                $ctx->getAuditActorUserId(),
                $ctx->requestId,
                $ctx
            );
            $this->invalidationService->invalidateActorsForTier($targetTier);
            $response = $this->jsonSuccess($this->responseFactory, ['id' => $accountId, 'deleted' => true]);
        } catch (MfaStepUpRequiredException $e) {
            $response = MfaStepUpResponseBuilder::buildFromException($this->responseFactory, $e, $request);
        } catch (ApiAccountProvisioningException $e) {
            $response = $this->buildProvisioningErrorResponse($e);
        }

        return $response;
    }

    /**
     * Inspects the compiled API surface (methods, actions, readable/writable fields) for an API account.
     */
    public function inspectAccount(
        ServerRequestInterface $request,
        int $accountId,
        PermissionContext $ctx,
        ?AppTier $tier = null,
    ): ResponseInterface {
        if (!$this->canViewPanel($ctx)) {
            return $this->jsonError($this->responseFactory, self::ERR_ACCESS_DENIED, 403);
        }

        $targetTier = $tier ?? $this->resolveTargetTier($request);
        $account = $this->managementService->findAccountById($targetTier->tierId(), $accountId);
        if ($account === null) {
            return $this->jsonError($this->responseFactory, self::ERR_NOT_FOUND, 404);
        }

        $actor = $this->managementService->buildActorFromAccountRow($targetTier, $account);
        $manifest = $this->actorCompiler->loadOrCompileForActor($actor);

        return $this->jsonSuccess($this->responseFactory, [
            'account'                => $account,
            'tier'                   => $targetTier->value,
            'api_plane'              => $manifest->plane->value,
            'permission_vector_hash' => $manifest->permissionVectorHash,
            'tier_epoch'             => $manifest->tierEpoch,
            'actor_perm_epoch'       => $manifest->actorPermEpoch,
            'method_count'           => count($manifest->methodsByCode),
            'ephemeral_token_codes'  => $manifest->ephemeralTokenMethodCodes,
            'fields_read'            => $manifest->fieldsReadByModule,
            'fields_write'           => $manifest->fieldsWriteByModule,
            'methods'                => $this->managementService->summarizeCompiledMethods(
                $targetTier,
                $manifest->methodsByCode
            ),
        ]);
    }

    /**
     * Exports personalized OpenAPI 3.1 JSON tailored strictly to the given API account.
     */
    public function exportAccountOpenApi(
        ServerRequestInterface $request,
        int $accountId,
        PermissionContext $ctx,
        ?AppTier $tier = null,
    ): ResponseInterface {
        if (!$this->canViewPanel($ctx)) {
            return $this->jsonError($this->responseFactory, self::ERR_ACCESS_DENIED, 403);
        }

        $targetTier = $tier ?? $this->resolveTargetTier($request);
        $account = $this->managementService->findAccountById($targetTier->tierId(), $accountId);
        if ($account === null) {
            return $this->jsonError($this->responseFactory, self::ERR_NOT_FOUND, 404);
        }

        $actor = $this->managementService->buildActorFromAccountRow($targetTier, $account);
        $manifest = $this->actorCompiler->loadOrCompileForActor($actor);
        $specJson = $this->openApiFilter->buildForActor(
            $manifest,
            (string) ($account['name'] ?? ('API Account #' . $accountId))
        );

        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($specJson);

        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Recompiles Level-1 Tier and Level-2 Actor API manifests on demand (`POST /api/v1/system/api-compiler/rebuild`).
     */
    public function rebuildTierManifest(
        ServerRequestInterface $request,
        PermissionContext $ctx,
        ?AppTier $tier = null,
    ): ResponseInterface {
        if (!$this->canActionPanel($ctx, 'edit')) {
            return $this->jsonError($this->responseFactory, self::ERR_EDIT_REQUIRED, 403);
        }

        $targetTier = $tier ?? $this->resolveTargetTier($request);
        $manifest = $this->invalidationService->rebuildTier($targetTier);

        return $this->jsonSuccess($this->responseFactory, [
            'tier'           => $manifest->tier->value,
            'epoch'          => $manifest->epoch,
            'method_count'   => count($manifest->methodsByCode),
            'active_modules' => $manifest->activeModules,
        ]);
    }

    private function buildProvisioningErrorResponse(ApiAccountProvisioningException $e): ResponseInterface
    {
        $code = str_starts_with($e->getMessage(), self::ERR_CEILING_PREFIX) ? 403 : 422;

        return $this->jsonError($this->responseFactory, $e->getMessage(), $code);
    }

    private function resolveTargetTier(ServerRequestInterface $request): AppTier
    {
        $raw = SystemLevelResolver::extractRequestTier($request) ?? '';
        if ($raw !== '') {
            $parsed = AppTier::tryFromProfile($raw);
            if ($parsed !== null) {
                return $parsed;
            }
        }
        $attrTier = $request->getAttribute('app_tier');

        return $attrTier instanceof AppTier ? $attrTier : AppTier::panel();
    }

    private function canViewPanel(PermissionContext $ctx): bool
    {
        return $ctx->isAuthenticated() && $ctx->actorTierId === AppTier::panel()->tierId()
            && $this->permissionGuard !== null
            && $this->permissionGuard->canView($ctx, self::MODULE_NAME, self::MODULE_NAME);
    }

    private function canActionPanel(PermissionContext $ctx, string $action): bool
    {
        return $ctx->isAuthenticated() && $ctx->actorTierId === AppTier::panel()->tierId()
            && $this->permissionGuard !== null
            && $this->permissionGuard->canAction($ctx, $action, self::MODULE_NAME);
    }
}
