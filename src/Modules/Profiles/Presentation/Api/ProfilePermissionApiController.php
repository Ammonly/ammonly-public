<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Profiles\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Profiles\Application\Service\ProfilePermissionServiceInterface;
use App\Modules\Profiles\Domain\Model\PermissionProfile;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Profile Permission REST API Controller.
 *
 * Exposes endpoints for managing functional and field-level permissions of profiles.
 *
 * @package App\Modules\Profiles\Presentation\Api
 */
final readonly class ProfilePermissionApiController
{
    use ApiResponseTrait;

    private const string CONTENT_TYPE = 'Content-Type';
    private const string APP_JSON     = 'application/json';
    private const string ERR_SUPERUSER_REQUIRED = 'Superuser privileges required';
    private const string ERR_AUTH_REQUIRED      = 'Authentication required';
    private const string ERR_ACCESS_DENIED      = 'Access denied.';
    private const string MODULE_PROFILES        = 'system_profiles';
    private const string ACTION_MANAGE_PERMS    = 'manage_permissions';

    public function __construct(
        private ProfilePermissionServiceInterface $service,
        private PermissionContextFactory          $contextFactory,
        private ResponseFactoryInterface          $responseFactory,
        private ?PermissionGuard                  $permissionGuard = null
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
            $scope = match ((int) $rawScope) {
                1 => 'panel',
                2 => 'helpdesk',
                3 => 'crm',
                4 => 'shop',
                default => null,
            };
        } elseif (is_string($rawScope)) {
            $scope = match (strtolower(trim($rawScope))) {
                'admin', 'panel', 'platform' => 'panel',
                'helpdesk', 'tenant'         => 'helpdesk',
                'user', 'crm'                => 'crm',
                'shop'                       => 'shop',
                'all'                        => 'all',
                default                      => null,
            };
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

    /**
     * Saves full permissions matrix (modules and fields) in one atomic transaction.
     *
     * @param ServerRequestInterface $request   Incoming HTTP request with JSON body.
     * @param int                    $profileId Target profile ID.
     * @return ResponseInterface JSON response.
     */
    public function saveMatrix(ServerRequestInterface $request, int $profileId): ResponseInterface
    {
        $denied = $this->requireManagePermission($request, $profileId);
        if ($denied !== null) {
            return $denied;
        }

        $data = $this->parseJsonBody($request);
        /** @var list<array<string, mixed>> $modules */
        $modules = is_array($data['modules'] ?? null) ? $data['modules'] : [];
        /** @var list<array<string, mixed>> $fields */
        $fields = is_array($data['fields'] ?? null) ? $data['fields'] : [];
        /** @var list<array<string, mixed>> $actions */
        $actions = is_array($data['actions'] ?? null) ? $data['actions'] : [];

        try {
            $this->service->savePermissionMatrix($profileId, $modules, $fields, $actions);
        } catch (\InvalidArgumentException $e) {
            error_log('[ProfilePermissionApiController::saveMatrix] ' . $e->getMessage());

            return $this->jsonResponse(['error' => 'Invalid permission matrix payload'], 422);
        }

        return $this->jsonResponse(['success' => true]);
    }

    /** Updates module-level permissions for a specific module in a profile. */
    public function updateModule(ServerRequestInterface $request, int $profileId): ResponseInterface
    {
        $denied = $this->requireManagePermission($request, $profileId);
        if ($denied !== null) {
            return $denied;
        }

        $data = $this->parseJsonBody($request);
        $moduleName = trim((string) ($data['module_name'] ?? ''));
        if ($moduleName === '') {
            return $this->jsonResponse(['error' => 'Missing module_name'], 422);
        }

        $canView = (bool) ($data['can_view'] ?? false);
        $canCreate = (bool) ($data['can_create'] ?? false);
        $canEdit = (bool) ($data['can_edit'] ?? false);
        $canDelete = (bool) ($data['can_delete'] ?? false);
        $this->service->updateModulePermission(
            profileId:  $profileId,
            moduleName: $moduleName,
            canView:    $canView,
            canCreate:  $canCreate,
            canEdit:    $canEdit,
            canDelete:  $canDelete,
        );
        if (
            $this->service instanceof \App\Modules\Profiles\Application\Service\ProfilePermissionService
            && (array_key_exists('mfa_create', $data)
                || array_key_exists('mfa_edit', $data)
                || array_key_exists('mfa_delete', $data))
        ) {
            $this->service->updateModuleMfaPermissions(
                $profileId,
                $moduleName,
                $canCreate && (bool) ($data['mfa_create'] ?? false),
                $canEdit && (bool) ($data['mfa_edit'] ?? false),
                $canDelete && (bool) ($data['mfa_delete'] ?? false),
            );
        }

        return $this->jsonResponse(['success' => true]);
    }

    /** Bulk updates a specific action across all modules for a profile. */
    public function bulkUpdateModule(ServerRequestInterface $request, int $profileId): ResponseInterface
    {
        $denied = $this->requireManagePermission($request, $profileId);
        if ($denied !== null) {
            return $denied;
        }

        $data = $this->parseJsonBody($request);
        $action = (string) ($data['action'] ?? '');
        if (!in_array($action, ['view', 'create', 'edit', 'delete'], true) || !array_key_exists('value', $data)) {
            return $this->jsonResponse(['error' => 'Invalid action type or missing value'], 422);
        }

        $this->service->bulkUpdateModulePermission($profileId, $action, (bool) $data['value']);

        return $this->jsonResponse(['success' => true]);
    }

    /**
     * Updates field-level security permission for a single field in a profile.
     *
     * @param ServerRequestInterface $request   Incoming HTTP request with JSON body.
     * @param int                    $profileId Target profile ID.
     * @return ResponseInterface JSON response.
     */
    public function updateField(ServerRequestInterface $request, int $profileId): ResponseInterface
    {
        $denied = $this->requireManagePermission($request, $profileId);
        if ($denied !== null) {
            return $denied;
        }

        $data = $this->parseJsonBody($request);
        $moduleName = trim((string) ($data['module_name'] ?? ''));
        $fieldKey = trim((string) ($data['field_key'] ?? ''));
        $permission = (string) ($data['permission'] ?? '');

        if ($moduleName === '' || $fieldKey === '' || !in_array($permission, ['edit', 'view', 'hide'], true)) {
            return $this->jsonResponse(['error' => 'Invalid module_name, field_key, or permission'], 422);
        }

        $this->service->updateFieldPermission($profileId, $moduleName, $fieldKey, $permission);

        return $this->jsonResponse(['success' => true]);
    }

    /**
     * Bulk updates all fields of a module to the specified permission level.
     *
     * @param ServerRequestInterface $request   Incoming HTTP request with JSON body.
     * @param int                    $profileId Target profile ID.
     * @return ResponseInterface JSON response.
     */
    public function bulkUpdateField(ServerRequestInterface $request, int $profileId): ResponseInterface
    {
        $denied = $this->requireManagePermission($request, $profileId);
        if ($denied !== null) {
            return $denied;
        }

        $data = $this->parseJsonBody($request);
        $moduleName = trim((string) ($data['module_name'] ?? ''));
        $permission = (string) ($data['permission'] ?? '');

        if ($moduleName === '' || !in_array($permission, ['edit', 'view', 'hide'], true)) {
            return $this->jsonResponse(['error' => 'Invalid module_name or permission'], 422);
        }

        $this->service->bulkUpdateFieldPermissions($profileId, $moduleName, $permission);

        return $this->jsonResponse(['success' => true]);
    }

    /**
     * Updates permission for a single action in a profile.
     *
     * @param ServerRequestInterface $request   Incoming HTTP request with JSON body.
     * @param int                    $profileId Target profile ID.
     * @return ResponseInterface JSON response.
     */
    public function updateAction(ServerRequestInterface $request, int $profileId): ResponseInterface
    {
        $denied = $this->requireManagePermission($request, $profileId);
        if ($denied !== null) {
            return $denied;
        }

        $data = $this->parseJsonBody($request);
        $actionName = trim((string) ($data['action_name'] ?? ''));
        $moduleName = isset($data['module_name']) && trim((string) $data['module_name']) !== ''
            ? trim((string) $data['module_name'])
            : null;
        $isPermitted = (bool) ($data['is_permitted'] ?? $data['is_granted'] ?? false);

        if ($actionName === '') {
            return $this->jsonResponse(['error' => 'Missing action_name'], 422);
        }

        $this->service->updateActionPermission($profileId, $actionName, $moduleName, $isPermitted);
        if (
            $this->service instanceof \App\Modules\Profiles\Application\Service\ProfilePermissionService
            && array_key_exists('require_mfa', $data)
        ) {
            $this->service->updateActionMfaPermission(
                $profileId,
                $actionName,
                $moduleName,
                $isPermitted && (bool) $data['require_mfa']
            );
        }

        return $this->jsonResponse(['success' => true]);
    }

    /** Builds standard JSON HTTP response. @param array<string, mixed> $data */
    private function jsonResponse(array $data, int $status = 200): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status)
            ->withHeader(self::CONTENT_TYPE, self::APP_JSON);
        $response->getBody()->write((string) json_encode($data, JSON_UNESCAPED_UNICODE));

        return $response;
    }

    private function requireManagePermission(ServerRequestInterface $request, int $profileId): ?ResponseInterface
    {
        $context = $this->contextFactory->createFromRequest($request);

        return match (true) {
            !$context->isAuthenticated() => $this->jsonResponse(['error' => self::ERR_AUTH_REQUIRED], 401),
            !$this->canManagePermissions($context) =>
                $this->jsonResponse(['error' => self::ERR_SUPERUSER_REQUIRED], 403),
            $profileId <= 0 => $this->jsonResponse(['error' => 'Invalid profile_id'], 422),
            default => null,
        };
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
