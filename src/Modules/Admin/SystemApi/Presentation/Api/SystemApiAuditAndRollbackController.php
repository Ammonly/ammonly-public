<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\SystemApi\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Compiler\ApiManifestInvalidationService;
use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Domain\Model\ApiOwnershipMode;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Admin\SystemApi\Application\DTO\ProvisionApiAccountDto;
use App\Modules\Admin\SystemApi\Application\DTO\RollbackApiAccountVersionDto;
use App\Modules\Admin\SystemApi\Application\Service\ApiAccountProvisioningService;
use App\Modules\Admin\SystemApi\Domain\Exception\ApiAccountProvisioningException;
use App\Modules\Admin\SystemApi\Domain\Repository\ApiAccountAdminRepositoryInterface;
use App\Modules\Admin\SystemApi\Domain\Repository\SecurityConfigVersionRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use App\Shared\Utils\JsonArrayHelper;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Serves version snapshots (`diff` & `rollback`), live `logs_api` call history,
 * and per-tier binding options (`users`, `profiles`, `access`) for `system_api` (`#295`).
 *
 * @package App\Modules\Admin\SystemApi\Presentation\Api
 */
final readonly class SystemApiAuditAndRollbackController
{
    use ApiResponseTrait;

    private const string MODULE_NAME = 'system_api';
    private const string ERR_ACCESS_DENIED = 'Access denied to system_api.';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ApiAccountAdminRepositoryInterface $accountRepo,
        private SecurityConfigVersionRepositoryInterface $versionRepo,
        private ApiAccountProvisioningService $provisioningService,
        private ApiManifestInvalidationService $invalidationService,
        private ?PermissionGuard $permissionGuard = null,
        private ?TierApiClientInterface $remoteTierClient = null,
        private RequestValidationService $validationService = new RequestValidationService(),
    ) {
    }

    /** Returns non-superuser tier users, profiles, and access rules for Studio dropdowns. */
    public function listTierBindingOptions(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        if (!$this->canViewPanel($ctx)) {
            return $this->jsonError($this->responseFactory, self::ERR_ACCESS_DENIED, 403);
        }
        $tier = $this->resolveTargetTier($request);
        $opts = $this->accountRepo->listBindingOptions($tier->tierId());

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
            'versions'   => $this->versionRepo->listVersions(self::MODULE_NAME, $accountId, $tier->tierId(), 30),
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
        $targetVersion = $versionNo > 0
            ? $this->versionRepo->findVersion(self::MODULE_NAME, $accountId, $tier->tierId(), $versionNo)
            : null;
        $existing = $this->accountRepo->findById($tier->tierId(), $accountId);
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
            'logs'       => $this->accountRepo->listAccountLogs($tier->tierId(), $accountId, $limit),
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
            $dto = $this->buildRollbackDto($tier, $existing, $snap);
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

    /**
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $snap
     */
    private function buildRollbackDto(AppTier $tier, array $existing, array $snap): ProvisionApiAccountDto
    {
        $merged = array_merge($existing, $snap);
        $plane = ApiPlane::tryFromSegment((string) ($merged['api_plane'] ?? 'user')) ?? ApiPlane::User;
        $rawMode = is_string($merged['ownership_mode'] ?? null) ? $merged['ownership_mode'] : null;
        $own = ApiOwnershipMode::tryFromValue($rawMode);
        $scopes = $this->decodeStringList($merged['scopes'] ?? null);
        $allowedIps = $this->decodeStringList($merged['allowed_ips'] ?? null);

        return new ProvisionApiAccountDto(
            tierId:             $tier->tierId(),
            name:               (string) ($merged['name'] ?? 'API Account'),
            apiPlane:           $plane,
            boundUserId:        isset($merged['bound_user_id']) ? (int) $merged['bound_user_id'] : null,
            profileId:          max(1, (int) ($merged['profile_id'] ?? 1)),
            accessId:           max(1, (int) ($merged['access_id'] ?? 1)),
            ownershipMode:      $own,
            scopes:             $scopes,
            allowedIps:         $allowedIps,
            mtlsFingerprint:    is_string($merged['mtls_fingerprint'] ?? null) ? $merged['mtls_fingerprint'] : null,
            rateLimitPerMinute: max(1, (int) ($merged['rate_limit'] ?? 120)),
            maxRecordsPerHour:  max(1, (int) ($merged['max_records_per_hour'] ?? 10000)),
            expiresAt:          is_string($merged['expires_at'] ?? null) ? $merged['expires_at'] : null,
            specialAccess:      isset($merged['special_access']) ? (int) $merged['special_access'] : 1,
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
        $raw = \App\Core\Engine\Application\Service\SystemLevelResolver::extractRequestTier($request) ?? '';

        return ($raw !== '' ? AppTier::tryFromProfile($raw) : null) ?? AppTier::panel();
    }
}
