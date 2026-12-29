<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\SystemApi\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Compiler\ApiManifestInvalidationService;
use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\SystemApi\Application\DTO\RollbackApiAccountVersionDto;
use App\Modules\Panel\Identity\SystemApi\Application\Service\ApiAccountProvisioningService;
use App\Modules\Panel\Identity\SystemApi\Application\Service\SystemApiManagementApplicationService;
use App\Modules\Panel\Identity\SystemApi\Domain\Exception\ApiAccountProvisioningException;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Serves version snapshots (`diff` & `rollback`), live `logs_api` call history,
 * and per-tier binding options (`users`, `profiles`, `access`) for `system_api` (`#295`).
 *
 * @package App\Modules\Panel\Identity\SystemApi\Presentation\Api
 */
final readonly class SystemApiAuditAndRollbackController
{
    use ApiResponseTrait;

    private const string MODULE_NAME = 'system_api';
    private const string ERR_ACCESS_DENIED = 'Access denied to system_api.';

    private SystemApiManagementApplicationService $managementService;

    /**
     * @param SystemApiManagementApplicationService|object $accountRepo
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        object $accountRepo,
        ?object $versionRepo,
        private ApiAccountProvisioningService $provisioningService,
        private ApiManifestInvalidationService $invalidationService,
        private ?PermissionGuard $permissionGuard = null,
        private ?TierApiClientInterface $remoteTierClient = null,
        private RequestValidationService $validationService = new RequestValidationService(),
    ) {
        $this->managementService = SystemApiManagementApplicationService::fromControllerArgs(
            $accountRepo,
            $versionRepo
        );
    }

    /** Returns non-superuser tier users, profiles, and access rules for Studio dropdowns. */
    public function listTierBindingOptions(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        if (!$this->canViewPanel($ctx)) {
            return $this->jsonError($this->responseFactory, self::ERR_ACCESS_DENIED, 403);
        }
        $tier = $this->resolveTargetTier($request);
        $opts = $this->managementService->listBindingOptions($tier->tierId());

        return $this->jsonSuccess($this->responseFactory, [
            'tier'     => $tier->value,
            'users'    => $opts['users'],
            'profiles' => $opts['profiles'],
            'access'   => $opts['access'],
        ]);
    }

    /** Lists immutable version snapshots with computed field diffs for an API account. */
    public function listVersions(
        ServerRequestInterface $request,
        int $accountId,
        PermissionContext $ctx,
    ): ResponseInterface {
        if (!$this->canViewPanel($ctx)) {
            return $this->jsonError($this->responseFactory, self::ERR_ACCESS_DENIED, 403);
        }
        $tier = $this->resolveTargetTier($request);

        return $this->jsonSuccess($this->responseFactory, [
            'tier'       => $tier->value,
            'account_id' => $accountId,
            'versions'   => $this->managementService->listVersions(self::MODULE_NAME, $accountId, $tier->tierId(), 30),
        ]);
    }

    /** Restores non-secret bindings of an API account to a prior `version_no` snapshot. */
    public function rollbackVersion(
        ServerRequestInterface $request,
        int $accountId,
        PermissionContext $ctx,
    ): ResponseInterface {
        if (!$this->canActionPanel($ctx, 'edit')) {
            return $this->jsonError($this->responseFactory, 'Edit permission required on system_api.', 403);
        }
        $tier = $this->resolveTargetTier($request);
        $val = $this->validationService->validateRequest($request, RollbackApiAccountVersionDto::class);
        $versionNo = $val->dto instanceof RollbackApiAccountVersionDto ? $val->dto->versionNo : 0;
        $targetVersion = $this->managementService->findVersion(
            self::MODULE_NAME,
            $accountId,
            $tier->tierId(),
            $versionNo
        );
        $existing = $this->managementService->findAccountById($tier->tierId(), $accountId);
        if ($targetVersion === null || $existing === null) {
            return $this->jsonError($this->responseFactory, 'Target version or API account not found.', 404);
        }

        return $this->executeRollback($tier, $accountId, $versionNo, $existing, $targetVersion, $ctx);
    }

    /** Lists recent API calls executed by this API account from `{prefix}logs_api_requests_records`. */
    public function listAccountLogs(
        ServerRequestInterface $request,
        int $accountId,
        PermissionContext $ctx,
    ): ResponseInterface {
        if (!$this->canViewPanel($ctx)) {
            return $this->jsonError($this->responseFactory, self::ERR_ACCESS_DENIED, 403);
        }
        $tier = $this->resolveTargetTier($request);
        $limit = max(1, min(100, (int) ($request->getQueryParams()['limit'] ?? 25)));

        return $this->jsonSuccess($this->responseFactory, [
            'tier'       => $tier->value,
            'account_id' => $accountId,
            'logs'       => $this->managementService->listAccountLogs($tier->tierId(), $accountId, $limit),
        ]);
    }

    /**
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $targetVersion
     */
    private function executeRollback(
        AppTier $tier,
        int $accountId,
        int $versionNo,
        array $existing,
        array $targetVersion,
        PermissionContext $ctx,
    ): ResponseInterface {
        try {
            $snap = is_array($targetVersion['after_snapshot'] ?? null) ? $targetVersion['after_snapshot'] : [];
            $dto = $this->managementService->buildRollbackDto($tier, $existing, $snap);
            $this->provisioningService->updateAccountBindings(
                $accountId,
                $dto,
                $ctx->getAuditActorUserId(),
                $ctx->requestId,
                $ctx
            );
            $this->invalidationService->invalidateActorsForTier($tier);
            $this->triggerRemoteRebuildIfConfigured($tier);
        } catch (ApiAccountProvisioningException $e) {
            $code = str_starts_with($e->getMessage(), 'Privilege ceiling') ? 403 : 422;

            return $this->jsonError($this->responseFactory, $e->getMessage(), $code);
        }

        return $this->jsonSuccess($this->responseFactory, [
            'account_id'       => $accountId,
            'restored_version' => $versionNo,
            'rolled_back'      => true,
        ]);
    }

    private function canViewPanel(PermissionContext $ctx): bool
    {
        return $ctx->isAuthenticated()
            && $ctx->actorTierId === AppTier::panel()->tierId()
            && $this->permissionGuard !== null
            && $this->permissionGuard->canView($ctx, self::MODULE_NAME, self::MODULE_NAME);
    }

    private function canActionPanel(PermissionContext $ctx, string $action): bool
    {
        return $ctx->isAuthenticated()
            && $ctx->actorTierId === AppTier::panel()->tierId()
            && $this->permissionGuard !== null
            && $this->permissionGuard->canAction($ctx, $action, self::MODULE_NAME);
    }

    private function triggerRemoteRebuildIfConfigured(AppTier $tier): void
    {
        if ($this->remoteTierClient === null || $tier->isControlPlane()) {
            return;
        }
        $this->remoteTierClient->post($tier, '/api/v1/system/api-compiler/rebuild', [], ApiPlane::System);
    }

    private function resolveTargetTier(ServerRequestInterface $request): AppTier
    {
        $raw = SystemLevelResolver::extractRequestTier($request) ?? '';

        return ($raw !== '' ? AppTier::tryFromProfile($raw) : null) ?? AppTier::panel();
    }
}
