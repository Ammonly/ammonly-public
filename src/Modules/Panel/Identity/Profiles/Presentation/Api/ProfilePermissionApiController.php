<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Profiles\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\{PermissionContextFactory, PermissionGuard};
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\StepUp\Exception\MfaStepUpRequiredException;
use App\Core\Security\StepUp\Http\MfaStepUpResponseBuilder;
use App\Modules\Panel\Identity\Profiles\Application\DTO\ProfilePermissionMutationDto;
use App\Modules\Panel\Identity\Profiles\Application\Service\{
    ProfilePermissionService, ProfilePermissionServiceInterface,
};
use App\Modules\Panel\Identity\Profiles\Domain\Model\PermissionProfile;
use App\Shared\Infrastructure\{Http\ApiResponseTrait, Validation\RequestValidationService};
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};

/**
 * Profile Permission REST API Controller.
 *
 * Exposes endpoints for managing functional and field-level permissions of profiles.
 *
 * @package App\Modules\Panel\Identity\Profiles\Presentation\Api
 */
final readonly class ProfilePermissionApiController
{
    use ApiResponseTrait;

    private const string ERR_SUPERUSER_REQUIRED = 'Superuser privileges required';
    private const string ERR_AUTH_REQUIRED      = 'Authentication required';
    private const string ERR_ACCESS_DENIED      = 'Access denied.';
    private const string MODULE_PROFILES        = 'system_profiles';
    private const string ACTION_MANAGE_PERMS    = 'manage_permissions';

    public function __construct(
        private ProfilePermissionServiceInterface $service,
        private PermissionContextFactory          $contextFactory,
        private ResponseFactoryInterface          $responseFactory,
        private ?PermissionGuard                  $permissionGuard = null,
        private RequestValidationService          $validationService = new RequestValidationService(),
    ) {
    }

    /** Returns list of all active permission profiles. */
    public function listProfiles(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->contextFactory->createFromRequest($request);
        if (!$context->isAuthenticated()) {
            return $this->jsonResponse(['error' => self::ERR_AUTH_REQUIRED], 401);
        }
        if (!$this->canViewProfiles($context)) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_ACCESS_DENIED], 403);
        }

        $profiles = $this->service->getAllProfiles();
        $data = array_map(static fn (PermissionProfile $p): array => [
            'id'          => $p->id,
            'name'        => $p->name,
            'code'        => $p->code,
            'description' => $p->description,
            'status'      => $p->isActive ? 'active' : 'inactive',
            'app_profile' => $p->appProfile,
            'is_system'   => $p->recordStatus === 1,
        ], $profiles);

        return $this->jsonResponse(['success' => true, 'data' => $data]);
    }

    /** Returns full module & field permissions matrix for a profile. */
    public function matrix(ServerRequestInterface $request, int $profileId): ResponseInterface
    {
        $context = $this->contextFactory->createFromRequest($request);
        if (!$context->isAuthenticated()) {
            return $this->jsonResponse(['error' => self::ERR_AUTH_REQUIRED], 401);
        }
        if (!$this->canViewProfiles($context)) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_ACCESS_DENIED], 403);
        }

        $params = $request->getQueryParams();
        $rawScope = $params['level'] ?? ($params['scope'] ?? null);
        $scope = null;
        if (is_numeric($rawScope)) {
            $scope = \App\Core\Tier\Domain\Model\AppTier::tryFromTierId((int) $rawScope)?->value;
        } elseif (is_string($rawScope)) {
            $cleanScope = strtolower(trim($rawScope));
            $scope = $cleanScope === 'all'
                ? 'all'
                : \App\Core\Tier\Domain\Model\AppTier::tryFromProfile($cleanScope)?->value;
        }

        $matrix = $this->service->buildPermissionMatrix($profileId, $scope);

        return $this->jsonResponse([
            'success' => true,
            'data'    => $matrix,
        ]);
    }

    private function validateUserAccess(ServerRequestInterface $request, int $userId): ?ResponseInterface
    {
        if ($userId <= 0) {
            return $this->jsonResponse(['success' => false, 'error' => 'Invalid user identifier.'], 400);
        }

        $context = $this->contextFactory->createFromRequest($request);
        if (!$context->isAuthenticated()) {
            return $this->jsonResponse(['error' => self::ERR_AUTH_REQUIRED], 401);
        }

        $canAccess = $this->permissionGuard !== null && (
            $context->actorUserId === $userId
            || $this->permissionGuard->canAction($context, self::ACTION_MANAGE_PERMS, self::MODULE_PROFILES)
        );

        return !$canAccess
            ? $this->jsonResponse(['success' => false, 'error' => self::ERR_ACCESS_DENIED], 403)
            : null;
    }

    /** Returns full module & field permissions matrix for a specific user. */
    public function userProfileMatrix(ServerRequestInterface $request, int $userId): ResponseInterface
    {
        $error = $this->validateUserAccess($request, $userId);
        if ($error !== null) {
            return $error;
        }

        $matrix = $this->service->buildUserPermissionMatrix($userId);

        return $this->jsonResponse([
            'success' => true,
            'data'    => $matrix,
        ]);
    }

    /** Saves full permissions matrix (modules, fields, actions) in one atomic transaction. */
    public function saveMatrix(ServerRequestInterface $request, int $profileId): ResponseInterface
    {
        [$dto, $denied] = $this->authorizeAndHydrate($request, $profileId);
        if ($denied !== null || $dto === null) {
            return $denied ?? $this->jsonResponse(['error' => 'Invalid permission matrix payload'], 422);
        }

        try {
            $this->service->savePermissionMatrix($profileId, $dto->modules, $dto->fields, $dto->actions);
        } catch (\InvalidArgumentException $e) {
            error_log('[ProfilePermissionApiController::saveMatrix] ' . $e->getMessage());

            return $this->jsonResponse(['error' => 'Invalid permission matrix payload'], 422);
        }

        return $this->jsonResponse(['success' => true]);
    }

    /** Updates module-level permissions for a specific module in a profile. */
    public function updateModule(ServerRequestInterface $request, int $profileId): ResponseInterface
    {
        [$dto, $denied] = $this->authorizeAndHydrate($request, $profileId);
        if ($denied !== null || $dto === null) {
            return $denied ?? $this->jsonResponse(['error' => 'Missing module_name'], 422);
        }
        $moduleName = trim($dto->moduleName);
        if ($moduleName === '') {
            return $this->jsonResponse(['error' => 'Missing module_name'], 422);
        }

        $this->service->updateModulePermission(
            $profileId, $moduleName, $dto->canView, $dto->canCreate, $dto->canEdit, $dto->canDelete
        );
        if ($this->service instanceof ProfilePermissionService && $dto->hasModuleMfaOverride()) {
            $this->service->updateModuleMfaPermissions(
                $profileId,
                $moduleName,
                $dto->canCreate && (bool) $dto->mfaCreate,
                $dto->canEdit && (bool) $dto->mfaEdit,
                $dto->canDelete && (bool) $dto->mfaDelete,
            );
        }

        return $this->jsonResponse(['success' => true]);
    }

    /** Bulk updates a specific action across all modules for a profile. */
    public function bulkUpdateModule(ServerRequestInterface $request, int $profileId): ResponseInterface
    {
        [$dto, $denied] = $this->authorizeAndHydrate($request, $profileId);
        if ($denied !== null || $dto === null) {
            return $denied ?? $this->jsonResponse(['error' => 'Invalid action type or missing value'], 422);
        }
        if (!in_array($dto->action, ['view', 'create', 'edit', 'delete'], true) || $dto->value === null) {
            return $this->jsonResponse(['error' => 'Invalid action type or missing value'], 422);
        }

        $this->service->bulkUpdateModulePermission($profileId, $dto->action, $dto->value);

        return $this->jsonResponse(['success' => true]);
    }

    /** Updates field-level security permission for a single field in a profile. */
    public function updateField(ServerRequestInterface $request, int $profileId): ResponseInterface
    {
        [$dto, $denied] = $this->authorizeAndHydrate($request, $profileId);
        if ($denied !== null || $dto === null) {
            return $denied ?? $this->jsonResponse(['error' => 'Invalid module_name, field_key, or permission'], 422);
        }
        $moduleName = trim($dto->moduleName);
        $fieldKey = trim($dto->fieldKey);
        if ($moduleName === '' || $fieldKey === '' || !in_array($dto->permission, ['edit', 'view', 'hide'], true)) {
            return $this->jsonResponse(['error' => 'Invalid module_name, field_key, or permission'], 422);
        }

        $this->service->updateFieldPermission($profileId, $moduleName, $fieldKey, $dto->permission);

        return $this->jsonResponse(['success' => true]);
    }

    /** Bulk updates all fields of a module to the specified permission level. */
    public function bulkUpdateField(ServerRequestInterface $request, int $profileId): ResponseInterface
    {
        [$dto, $denied] = $this->authorizeAndHydrate($request, $profileId);
        if ($denied !== null || $dto === null) {
            return $denied ?? $this->jsonResponse(['error' => 'Invalid module_name or permission'], 422);
        }
        $moduleName = trim($dto->moduleName);
        if ($moduleName === '' || !in_array($dto->permission, ['edit', 'view', 'hide'], true)) {
            return $this->jsonResponse(['error' => 'Invalid module_name or permission'], 422);
        }

        $this->service->bulkUpdateFieldPermissions($profileId, $moduleName, $dto->permission);

        return $this->jsonResponse(['success' => true]);
    }

    /** Updates permission for a single action in a profile. */
    public function updateAction(ServerRequestInterface $request, int $profileId): ResponseInterface
    {
        [$dto, $denied] = $this->authorizeAndHydrate($request, $profileId);
        if ($denied !== null || $dto === null) {
            return $denied ?? $this->jsonResponse(['error' => 'Missing action_name'], 422);
        }
        $actionName = trim($dto->actionName);
        if ($actionName === '') {
            return $this->jsonResponse(['error' => 'Missing action_name'], 422);
        }
        $moduleName = trim($dto->moduleName) !== '' ? trim($dto->moduleName) : null;
        $isPermitted = $dto->resolveEffectiveActionGrant();

        $this->service->updateActionPermission($profileId, $actionName, $moduleName, $isPermitted);
        if ($this->service instanceof ProfilePermissionService && $dto->requireMfa !== null) {
            $this->service->updateActionMfaPermission(
                $profileId, $actionName, $moduleName, $isPermitted && $dto->requireMfa
            );
        }

        return $this->jsonResponse(['success' => true]);
    }

    /** Builds standard JSON HTTP response. @param array<string, mixed> $data */
    private function jsonResponse(array $data, int $status = 200): ResponseInterface
    {
        return $this->buildJsonResponse($this->responseFactory, $data, $status);
    }

    /** @return array{0: ?ProfilePermissionMutationDto, 1: ?ResponseInterface} */
    private function authorizeAndHydrate(ServerRequestInterface $request, int $profileId): array
    {
        $denied = $this->requireManagePermission($request, $profileId);
        if ($denied !== null) {
            return [null, $denied];
        }
        $val = $this->validationService->validateRequest($request, ProfilePermissionMutationDto::class);
        if (!$val->isValid || !$val->dto instanceof ProfilePermissionMutationDto) {
            return [null, $this->jsonResponse(['error' => $val->getFirstError() ?? 'Invalid payload'], 422)];
        }

        return [$val->dto, null];
    }

    private function requireManagePermission(ServerRequestInterface $request, int $profileId): ?ResponseInterface
    {
        $context = $this->contextFactory->createFromRequest($request);
        $response = match (true) {
            !$context->isAuthenticated() => $this->jsonResponse(['error' => self::ERR_AUTH_REQUIRED], 401),
            !$this->canManagePermissions($context) =>
                $this->jsonResponse(['error' => self::ERR_SUPERUSER_REQUIRED], 403),
            $profileId <= 0 => $this->jsonResponse(['error' => 'Invalid profile_id'], 422),
            !PermissionGuard::hasSuperuserCapability($context)
                && $context->actorProfileId !== null && $context->actorProfileId === $profileId
                => $this->jsonResponse(['error' => 'Self-profile privilege modification is forbidden.'], 403),
            default => null,
        };
        if ($response === null) {
            try {
                $this->permissionGuard?->assertOperationMfaStepUp($context, self::MODULE_PROFILES, 'edit');
                $this->permissionGuard?->assertDelegatedIdentityCeiling(
                    self::MODULE_PROFILES, $context, $context->actorTierId, $profileId, mutatesProfileGrants: true
                );
            } catch (MfaStepUpRequiredException $e) {
                $response = MfaStepUpResponseBuilder::buildFromException($this->responseFactory, $e, $request);
            } catch (PermissionDeniedException) {
                $response = $this->jsonResponse(['error' => self::ERR_ACCESS_DENIED], 403);
            }
        }

        return $response;
    }

    private function canViewProfiles(PermissionContext $context): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }

        return $this->permissionGuard->canView($context, self::MODULE_PROFILES)
            || $this->permissionGuard->canView($context, 'matrix', self::MODULE_PROFILES)
            || $this->permissionGuard->canAction($context, self::ACTION_MANAGE_PERMS, self::MODULE_PROFILES);
    }

    /** Checks whether actor has capability to manage profile permissions. */
    private function canManagePermissions(PermissionContext $context): bool
    {
        if (!$context->isAuthenticated() || $this->permissionGuard === null) {
            return false;
        }

        return $this->permissionGuard->canAction($context, self::ACTION_MANAGE_PERMS, self::MODULE_PROFILES);
    }
}
