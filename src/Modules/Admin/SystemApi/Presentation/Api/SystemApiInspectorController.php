<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\SystemApi\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Compiler\ActorApiCompilerService;
use App\Core\Api\Application\Compiler\ApiManifestInvalidationService;
use App\Core\Api\Application\Compiler\OpenApiSpecFilterService;
use App\Core\Api\Domain\Model\ApiActorIdentity;
use App\Core\Api\Domain\Model\ApiOwnershipMode;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Admin\SystemApi\Application\DTO\ProvisionApiAccountDto;
use App\Modules\Admin\SystemApi\Application\DTO\SystemApiAccountInputDto;
use App\Modules\Admin\SystemApi\Application\Service\ApiAccountProvisioningService;
use App\Modules\Admin\SystemApi\Domain\Exception\ApiAccountProvisioningException;
use App\Modules\Admin\SystemApi\Domain\Repository\ApiAccountAdminRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use App\Shared\Utils\JsonArrayHelper;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Validator\Validator;

/**
 * Panel Control-Plane REST Controller for Module `system_api` (`#295`, `/system/api`).
 *
 * Manages per-tier API accounts, one-time secret rotation, live Actor API Endpoint
 * inspection, personalized `openapi.json` export, and manual manifest recompilation.
 *
 * @package App\Modules\Admin\SystemApi\Presentation\Api
 */
final readonly class SystemApiInspectorController
{
    use ApiResponseTrait;

    private const string MODULE_NAME = 'system_api';
    private const string ERR_ACCESS_DENIED = 'Access denied to system_api.';
    private const string ERR_EDIT_REQUIRED = 'Edit permission required on system_api.';
    private const string ERR_NOT_FOUND = 'API account not found.';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ApiAccountAdminRepositoryInterface $accountRepo,
        private ApiAccountProvisioningService $provisioningService,
        private ActorApiCompilerService $actorCompiler,
        private ApiManifestInvalidationService $invalidationService,
        private OpenApiSpecFilterService $openApiFilter = new OpenApiSpecFilterService(),
        private ?PermissionGuard $permissionGuard = null,
        private RequestValidationService $validationService = new RequestValidationService(),
    ) {
    }

    /**
     * Lists all API accounts on the requested tier (`GET /api/v1/system/api-accounts`).
     */
    public function listAccounts(
        ServerRequestInterface $request,
        PermissionContext $ctx,
        ?AppTier $tier = null,
    ): ResponseInterface {
        if (!$this->canViewPanel($ctx)) {
            return $this->jsonError($this->responseFactory, self::ERR_ACCESS_DENIED, 403);
        }

        $targetTier = $tier ?? $this->resolveTargetTier($request);
        $accounts = $this->accountRepo->listByTier($targetTier->tierId());

        return $this->jsonSuccess($this->responseFactory, [
            'tier'     => $targetTier->value,
            'accounts' => $accounts,
        ]);
    }

    /**
     * Provisions a new external API account and returns its raw key/secret strictly once.
     */
    public function provisionAccount(
        ServerRequestInterface $request,
        PermissionContext $ctx,
        ?AppTier $tier = null,
    ): ResponseInterface {
        if (!$this->canActionPanel($ctx, 'create')) {
            return $this->jsonError($this->responseFactory, 'Create permission required on system_api.', 403);
        }

        $targetTier = $tier ?? $this->resolveTargetTier($request);
        $val = $this->validationService->validateRequest($request, SystemApiAccountInputDto::class);
        $inputDto = $val->dto instanceof SystemApiAccountInputDto ? $val->dto : new SystemApiAccountInputDto();

        try {
            $dto = $this->hydrateProvisionDto($targetTier, $inputDto->toBodyArray());
            $result = $this->provisioningService->provisionAccount(
                $dto,
                $ctx->getAuditActorUserId(),
                $ctx->requestId
            );
            $this->invalidationService->invalidateActorsForTier($targetTier);
        } catch (ApiAccountProvisioningException $e) {
            return $this->jsonError($this->responseFactory, $e->getMessage(), 422);
        }

        return $this->jsonSuccess($this->responseFactory, $result->toOneTimeDisplayArray(), 201);
    }

    /**
     * Rotates API key and optional client secret (`POST /api/v1/system/api-accounts/{id}/rotate-secret`).
     */
    public function rotateSecret(
        ServerRequestInterface $request,
        int $accountId,
        PermissionContext $ctx,
        ?AppTier $tier = null,
    ): ResponseInterface {
        if (!$this->canActionPanel($ctx, 'edit')) {
            return $this->jsonError($this->responseFactory, self::ERR_EDIT_REQUIRED, 403);
        }

        $targetTier = $tier ?? $this->resolveTargetTier($request);
        $val = $this->validationService->validateRequest($request, SystemApiAccountInputDto::class);
        $rotateClientSecret = $val->dto instanceof SystemApiAccountInputDto && $val->dto->rotateClientSecret;

        try {
            $result = $this->provisioningService->rotateCredentials(
                $targetTier->tierId(),
                $accountId,
                $rotateClientSecret,
                $ctx->getAuditActorUserId(),
                $ctx->requestId
            );
            $this->invalidationService->invalidateActorsForTier($targetTier);
        } catch (ApiAccountProvisioningException $e) {
            return $this->jsonError($this->responseFactory, $e->getMessage(), 422);
        }

        return $this->jsonSuccess($this->responseFactory, $result->toOneTimeDisplayArray());
    }

    /**
     * Soft-deletes (`special_access = 3`) a non-built-in API account (`DELETE /api/v1/system/api-accounts/{id}`).
     */
    public function deleteAccount(
        ServerRequestInterface $request,
        int $accountId,
        PermissionContext $ctx,
        ?AppTier $tier = null,
    ): ResponseInterface {
        if (!$this->canActionPanel($ctx, 'delete')) {
            return $this->jsonError($this->responseFactory, 'Delete permission required on system_api.', 403);
        }
        $targetTier = $tier ?? $this->resolveTargetTier($request);
        $existing = $this->accountRepo->findById($targetTier->tierId(), $accountId);
        if ($existing === null || !empty($existing['is_system_account'])) {
            return $existing === null
                ? $this->jsonError($this->responseFactory, self::ERR_NOT_FOUND, 404)
                : $this->jsonError($this->responseFactory, 'Built-in system API accounts cannot be deleted.', 422);
        }

        try {
            $dto = $this->hydrateProvisionDto($targetTier, array_merge($existing, ['special_access' => 3]));
            $this->provisioningService->updateAccountBindings(
                $accountId,
                $dto,
                $ctx->getAuditActorUserId(),
                $ctx->requestId
            );
            $this->invalidationService->invalidateActorsForTier($targetTier);
            $response = $this->jsonSuccess($this->responseFactory, ['id' => $accountId, 'deleted' => true]);
        } catch (ApiAccountProvisioningException $e) {
            $response = $this->jsonError($this->responseFactory, $e->getMessage(), 422);
        }

        return $response;
    }

    /**
     *Inspects the compiled API surface (methods, actions, readable/writable fields) for an API account.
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
        $account = $this->accountRepo->findById($targetTier->tierId(), $accountId);
        if ($account === null) {
            return $this->jsonError($this->responseFactory, self::ERR_NOT_FOUND, 404);
        }

        $actor = $this->buildActorFromAccountRow($targetTier, $account);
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
            'methods'                => $this->summarizeCompiledMethods($targetTier, $manifest->methodsByCode),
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
        $account = $this->accountRepo->findById($targetTier->tierId(), $accountId);
        if ($account === null) {
            return $this->jsonError($this->responseFactory, self::ERR_NOT_FOUND, 404);
        }

        $actor = $this->buildActorFromAccountRow($targetTier, $account);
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

    private function resolveTargetTier(ServerRequestInterface $request): AppTier
    {
        $query = $request->getQueryParams();
        $raw = is_string($query['tier'] ?? null) ? $query['tier'] : '';
        if ($raw !== '') {
            $parsed = AppTier::tryFromProfile($raw);
            if ($parsed !== null) {
                return $parsed;
            }
        }
        $attrTier = $request->getAttribute('app_tier');

        return $attrTier instanceof AppTier ? $attrTier : AppTier::panel();
    }

    /** @param array<string, mixed> $body */
    private function hydrateProvisionDto(AppTier $tier, array $body): ProvisionApiAccountDto
    {
        $plane = ApiPlane::tryFromSegment((string) ($body['api_plane'] ?? 'user')) ?? ApiPlane::User;
        $ownership = ApiOwnershipMode::tryFromValue(
            is_string($body['ownership_mode'] ?? null) ? $body['ownership_mode'] : null
        );
        $scopes = $this->decodeStringList($body['scopes'] ?? null);
        $allowedIps = $this->decodeStringList($body['allowed_ips'] ?? null);

        $dto = new ProvisionApiAccountDto(
            tierId:               $tier->tierId(),
            name:                 (string) ($body['name'] ?? ''),
            apiPlane:             $plane,
            boundUserId:          isset($body['bound_user_id']) ? (int) $body['bound_user_id'] : null,
            profileId:            (int) ($body['profile_id'] ?? 0),
            accessId:             (int) ($body['access_id'] ?? 0),
            ownershipMode:        $ownership,
            scopes:               $scopes,
            allowedIps:           $allowedIps,
            mtlsFingerprint:      is_string($body['mtls_fingerprint'] ?? null) ? $body['mtls_fingerprint'] : null,
            rateLimitPerMinute:   max(1, (int) ($body['rate_limit'] ?? 600)),
            maxRecordsPerHour:    max(1, (int) ($body['max_records_per_hour'] ?? 10000)),
            expiresAt:            is_string($body['expires_at'] ?? null) ? $body['expires_at'] : null,
            generateClientSecret: !empty($body['generate_client_secret']),
            description:          (string) ($body['description'] ?? ''),
            specialAccess:        isset($body['special_access']) ? (int) $body['special_access'] : 1,
        );
        $validation = (new Validator())->validate($dto);
        if (!$validation->isValid()) {
            throw ApiAccountProvisioningException::invalidIdentityBinding(
                implode('; ', $validation->getErrorMessages())
            );
        }

        return $dto;
    }

    /** @param array<string, mixed> $row */
    private function buildActorFromAccountRow(AppTier $tier, array $row): ApiActorIdentity
    {
        $plane = ApiPlane::tryFromSegment((string) ($row['api_plane'] ?? 'user')) ?? ApiPlane::User;
        $ownership = ApiOwnershipMode::tryFromValue(
            is_string($row['ownership_mode'] ?? null) ? $row['ownership_mode'] : null
        );
        $scopes = $this->decodeStringList($row['scopes'] ?? null);
        $isSystemRoot = !empty($row['is_system_account']) && $plane === ApiPlane::System;

        return new ApiActorIdentity(
            actorKey:             'api_key_' . (int) ($row['id'] ?? 0),
            tier:                 $tier,
            plane:                $plane,
            boundUserId:          max(1, (int) ($row['bound_user_id'] ?? 1)),
            profileId:            isset($row['profile_id']) ? (int) $row['profile_id'] : null,
            accessId:             isset($row['access_id']) ? (int) $row['access_id'] : null,
            structureIds:         [],
            ownershipMode:        $ownership,
            apiAccountId:         (int) ($row['id'] ?? 0),
            grantedScopes:        $scopes !== [] ? $scopes : null,
            rateLimitPerMinute:   max(1, (int) ($row['rate_limit'] ?? 600)),
            maxRecordsPerHour:    max(1, (int) ($row['max_records_per_hour'] ?? 10000)),
            hasSystemRootContext: $isSystemRoot,
        );
    }

    /** @return list<string> */
    private function decodeStringList(mixed $raw): array
    {
        if (is_string($raw) && trim($raw) !== '') {
            $raw = JsonArrayHelper::decode($raw);
        }

        return is_array($raw) ? array_values(array_filter($raw, 'is_string')) : [];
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

    /**
     * @param array<string, \App\Core\Api\Domain\Model\ApiMethodDefinition> $methods
     * @return list<array<string, mixed>>
     */
    private function summarizeCompiledMethods(AppTier $tier, array $methods): array
    {
        return array_values(array_map(static fn($def): array => [
            'method_code'           => $def->methodCode,
            'http_method'           => $def->httpMethod,
            'route'                 => $def->canonicalPlaneRoutePattern($tier),
            'module'                => $def->moduleName,
            'capability_type'       => $def->capabilityType,
            'capability_key'        => $def->capabilityKey,
            'requires_idempotency'  => $def->requiresIdempotency,
            'requires_step_up_sudo' => $def->requiresStepUpSudo,
        ], $methods));
    }
}
