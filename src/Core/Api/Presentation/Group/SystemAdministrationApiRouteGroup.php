<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Presentation\Api\AccessApiController;
use App\Core\Access\Presentation\Api\AccessDefinitionApiController;
use App\Core\Api\Application\Security\ControlPlaneMutationObserver;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\ModuleBuilder\Presentation\Api\ModuleBuilderApiController;
use App\Core\RecordView\Presentation\Api\ModuleViewDefaultsApiController;
use App\Core\Search\Presentation\Api\GlobalSearchApiController;
use App\Core\Search\Presentation\Api\SearchSettingsApiController;
use App\Core\Sharing\Presentation\Api\SharingPolicyApiController;
use App\Core\Template\Presentation\Api\ViewTemplateImportApiController;
use App\Core\Tier\Presentation\Api\ClusterNodeHandshakeApiController;
use App\Core\Tier\Presentation\Api\ServerInstancesApiController;
use App\Modules\Panel\Identity\Profiles\Presentation\Api\ProfilePermissionApiController;
use App\Modules\Panel\Identity\Structure\Presentation\Api\StructureApiController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};

/**
 * Handles REST API routing for Structure, Access, Profiles, Search, Module Builder,
 * and delegated Cluster/ServerInstances/TemplateImport endpoints with fail-closed CBAC.
 *
 * @package App\Core\Api\Presentation\Group
 */
final readonly class SystemAdministrationApiRouteGroup
{
    private const string ERR_DENIED = 'Access denied.';
    private const string PATH_SHARING_POLICIES = '/api/v1/security/sharing-policies';

    private SystemClusterAndInstancesRouteGroup $clusterAndInstancesGroup;

    public function __construct(
        private ?StructureApiController $structureApi = null,
        private ?AccessApiController $accessApi = null,
        private ?ProfilePermissionApiController $profileApi = null,
        private ?GlobalSearchApiController $searchApi = null,
        private ?SearchSettingsApiController $searchSettingsApi = null,
        private ?ModuleBuilderApiController $moduleBuilderApi = null,
        private ?ResponseFactoryInterface $factory = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?AccessDefinitionApiController $accessDefinitionApi = null,
        ?ServerInstancesApiController $serverInstancesApi = null,
        ?ClusterNodeHandshakeApiController $clusterNodeApi = null,
        private ?SharingPolicyApiController $sharingPolicyApi = null,
        ?ViewTemplateImportApiController $viewTemplateImportApi = null,
        private ?ControlPlaneMutationObserver $mutationObserver = null,
        private ?ModuleViewDefaultsApiController $moduleViewDefaultsApi = null,
    ) {
        $this->clusterAndInstancesGroup = new SystemClusterAndInstancesRouteGroup(
            $serverInstancesApi,
            $clusterNodeApi,
            $viewTemplateImportApi,
            $factory,
            $permissionGuard
        );
    }

    public function route(string $path, ServerRequestInterface $req, PermissionContext $ctx): ?ResponseInterface
    {
        $res = $this->clusterAndInstancesGroup->route($path, $req, $ctx)
            ?? $this->routeStructureEndpoints($path, $req, $ctx)
            ?? $this->routeAccessEndpoints($path, $req, $ctx)
            ?? $this->routeSharingPolicyEndpoints($path, $req, $ctx)
            ?? $this->routeAccessDefinitionEndpoints($path, $req)
            ?? $this->routeProfileEndpoints($path, $req, $ctx)
            ?? $this->routeSearchEndpoints($path, $req, $ctx)
            ?? $this->routeModuleBuilderEndpoints($path, $req, $ctx)
            ?? $this->routeModuleViewDefaultsEndpoints($path, $req, $ctx);
        if ($res !== null) {
            $this->mutationObserver?->observeAdminRouteMutation($path, $req, $ctx, $res->getStatusCode());
        }

        return $res;
    }

    private function routeSharingPolicyEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if ($this->sharingPolicyApi === null || !str_starts_with($path, self::PATH_SHARING_POLICIES)) {
            return null;
        }

        return match ([$path, $req->getMethod()]) {
            [self::PATH_SHARING_POLICIES, 'GET']            => $this->sharingPolicyApi->matrix($req, $ctx),
            [self::PATH_SHARING_POLICIES, 'POST']           => $this->sharingPolicyApi->update($req, $ctx),
            [self::PATH_SHARING_POLICIES . '/bulk', 'POST'] => $this->sharingPolicyApi->bulkUpdate($req, $ctx),
            default                                         => $this->factory?->createResponse(405),
        };
    }

    private function canStructure(PermissionContext $ctx, ?string $action = null): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }
        $guard = $this->permissionGuard;

        return $guard->canTool($ctx, 'structure')
            || array_any(
                ['system_structure', 'structure', 'system_structures'],
                static fn(string $target): bool => $action === null
                    ? $guard->canView($ctx, $target)
                    : $guard->canAction($ctx, $action, $target)
            );
    }

    private function routeStructureEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if ($this->structureApi === null || !str_starts_with($path, '/api/v1/structure')) {
            return null;
        }
        if (!$this->canStructure($ctx)) {
            return $this->jsonError(self::ERR_DENIED, 403);
        }

        return match (true) {
            $path === '/api/v1/structure/tree' && $req->getMethod() === 'GET' => $this->structureApi->tree($req, $ctx),
            (bool) preg_match('#^/api/v1/structure/map-points(?:/(\d+))?$#', $path, $m) && $req->getMethod() === 'GET'
                => $this->structureApi->mapPoints(!empty($m[1]) ? (int) $m[1] : 0, $req, $ctx),
            (bool) preg_match('#^/api/v1/structure/(\d+)/can-delete$#', $path, $m) && $req->getMethod() === 'GET'
                => $this->canStructure($ctx, 'delete')
                    ? $this->structureApi->checkCanDelete((int) $m[1], $req, $ctx)
                    : $this->jsonError(self::ERR_DENIED, 403),
            (bool) preg_match('#^/api/v1/structure/(\d+)/reassign$#', $path, $m) && $req->getMethod() === 'POST'
                => $this->canStructure($ctx, 'delete')
                    ? $this->structureApi->reassignAndDelete($req, (int) $m[1], $ctx)
                    : $this->jsonError(self::ERR_DENIED, 403),
            (bool) preg_match('#^/api/v1/structure/(\d+)/users$#', $path, $m) => match ($req->getMethod()) {
                'GET'  => $this->structureApi->users((int) $m[1], $req, $ctx),
                'POST' => $this->canStructure($ctx, 'edit')
                    ? $this->structureApi->syncUsers($req, (int) $m[1], $ctx)
                    : $this->jsonError(self::ERR_DENIED, 403),
                default => $this->factory?->createResponse(405),
            },
            default => null,
        };
    }

    private function routeAccessEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $context,
    ): ?ResponseInterface {
        if (
            str_starts_with($path, '/api/v1/access')
            && ($this->permissionGuard === null || !$this->permissionGuard->canView($context, 'matrix', 'access'))
        ) {
            return $this->jsonError('Superuser privileges are required for access management.', 403);
        }
        if ($this->accessApi === null) {
            return null;
        }
        $method = $req->getMethod();

        return match (true) {
            (bool) preg_match('#^/api/v1/access/rules/([a-zA-Z0-9_.-]+)$#', $path, $m) && $method === 'GET'
                => $this->accessApi->listRules($req, $m[1]),
            (bool) preg_match('#^/api/v1/access/rules/(\d+)$#', $path, $m) && $method === 'DELETE'
                => $this->accessApi->deleteRule($req, (int) $m[1]),
            $path === '/api/v1/access/matrix' && $method === 'GET' => $this->accessApi->matrix($req),
            $path === '/api/v1/access/module-level' && $method === 'POST' => $this->accessApi->updateModuleLevel($req),
            $path === '/api/v1/access/bulk-module-level' && $method === 'POST'
                => $this->accessApi->bulkUpdateModuleLevel($req),
            $path === '/api/v1/access/rules' && $method === 'POST' => $this->accessApi->createRule($req),
            (bool) preg_match('#^/api/v1/users/(\d+)/access-matrix$#', $path, $m) && $method === 'GET'
                => $this->accessApi->userAccessMatrix($req, (int) $m[1]),
            $path === '/api/v1/access/recompile' && $method === 'POST' => $this->accessApi->recompile($req),
            default => null,
        };
    }

    private function routeAccessDefinitionEndpoints(string $path, ServerRequestInterface $req): ?ResponseInterface
    {
        if ($this->accessDefinitionApi === null) {
            return null;
        }
        $method = $req->getMethod();

        return match (true) {
            ($path === '/api/v1/access-definitions' || $path === '/api/v1/access-definitions/') => match ($method) {
                'GET'   => $this->accessDefinitionApi->list($req),
                'POST'  => $this->accessDefinitionApi->create($req),
                default => null,
            },
            (bool) preg_match('#^/api/v1/access-definitions/(\d+)$#', $path, $m) => match ($method) {
                'GET'          => $this->accessDefinitionApi->detail($req, (int) $m[1]),
                'PUT', 'PATCH' => $this->accessDefinitionApi->update($req, (int) $m[1]),
                'DELETE'       => $this->accessDefinitionApi->delete($req, (int) $m[1]),
                default        => null,
            },
            (bool) preg_match('#^/api/v1/access-definitions/(\d+)/modules$#', $path, $m) && $method === 'GET'
                => $this->accessDefinitionApi->modules($req, (int) $m[1]),
            (bool) preg_match('#^/api/v1/access-definitions/(\d+)/module$#', $path, $m) && $method === 'POST'
                => $this->accessDefinitionApi->updateModule($req, (int) $m[1]),
            (bool) preg_match('#^/api/v1/access-definitions/(\d+)/rules$#', $path, $m) => match ($method) {
                'GET'   => $this->accessDefinitionApi->rules($req, (int) $m[1]),
                'POST'  => $this->accessDefinitionApi->createRule($req, (int) $m[1]),
                default => null,
            },
            (bool) preg_match('#^/api/v1/access-definitions/(\d+)/rules/(\d+)$#', $path, $m) && $method === 'DELETE'
                => $this->accessDefinitionApi->deleteRule($req, (int) $m[1], (int) $m[2]),
            default => null,
        };
    }

    private function routeProfileEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        $isProfileRoute = str_starts_with($path, '/api/v1/profiles') || str_contains($path, '/profile-matrix');
        if ($this->profileApi === null || !$isProfileRoute) {
            return null;
        }
        $canProfile = $this->permissionGuard !== null
            && ($this->permissionGuard->canView($ctx, 'matrix', 'access')
                || $this->permissionGuard->canAction($ctx, 'manage_permissions', 'access'));
        if (!$canProfile) {
            return $this->jsonError(self::ERR_DENIED, 403);
        }

        return $this->dispatchProfileEndpoint($path, $req->getMethod(), $req);
    }

    private function dispatchProfileEndpoint(
        string $path,
        string $method,
        ServerRequestInterface $req,
    ): ?ResponseInterface {
        if ($method === 'GET') {
            return match (true) {
                $path === '/api/v1/profiles' || $path === '/api/v1/profiles/'
                    => $this->profileApi?->listProfiles($req),
                (bool) preg_match('#^/api/v1/users/(\d+)/profile-matrix$#', $path, $m)
                    => $this->profileApi?->userProfileMatrix($req, (int) $m[1]),
                (bool) preg_match('#^/api/v1/profiles/(\d+)/matrix$#', $path, $m)
                    => $this->profileApi?->matrix($req, (int) $m[1]),
                default => null,
            };
        }
        if ($method !== 'POST' || preg_match('#^/api/v1/profiles/(\d+)/([a-z-]+)$#', $path, $m) !== 1) {
            return null;
        }

        $profileId = (int) $m[1];

        return match ($m[2]) {
            'matrix'      => $this->profileApi?->saveMatrix($req, $profileId),
            'module'      => $this->profileApi?->updateModule($req, $profileId),
            'bulk-module' => $this->profileApi?->bulkUpdateModule($req, $profileId),
            'field'       => $this->profileApi?->updateField($req, $profileId),
            'bulk-field'  => $this->profileApi?->bulkUpdateField($req, $profileId),
            'action'      => $this->profileApi?->updateAction($req, $profileId),
            default       => null,
        };
    }

    private function routeSearchEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        $method = $req->getMethod();
        if ($path === '/api/v1/search' && $method === 'GET' && $this->searchApi !== null) {
            return $ctx->isAuthenticated()
                ? $this->searchApi->search($req)
                : $this->jsonError(self::ERR_DENIED, 403);
        }
        if ($path === '/api/v1/search/settings' && $this->searchSettingsApi !== null) {
            return $this->dispatchSearchSettings($req, $method, $ctx);
        }

        return null;
    }

    private function dispatchSearchSettings(
        ServerRequestInterface $req,
        string $method,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if (!$ctx->isAuthenticated() || $ctx->actorUserId <= 0) {
            return $this->jsonError(self::ERR_DENIED, 403);
        }
        $hasGuard = $this->permissionGuard !== null;

        return match ($method) {
            'GET'  => $this->searchSettingsApi?->getSettings($req),
            'POST' => $hasGuard
                ? $this->searchSettingsApi?->saveSettings($req)
                : $this->jsonError(self::ERR_DENIED, 403),
            default => null,
        };
    }

    private function routeModuleBuilderEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        $isBuilderRoute = str_starts_with($path, '/api/v1/system/module-builder')
            || $path === '/api/v1/system/extensions/packages';
        if ($this->moduleBuilderApi === null || !$isBuilderRoute) {
            return null;
        }
        $method = $req->getMethod();
        if (!$this->canAccessModuleBuilder($path, $method, $ctx)) {
            return $this->jsonError(self::ERR_DENIED, 403);
        }

        return match (true) {
            $path === '/api/v1/system/extensions/packages' && $method === 'GET'
                => $this->moduleBuilderApi->extensionPackages($req, $ctx),
            $path === '/api/v1/system/module-builder/metadata-options' && $method === 'GET'
                => $this->moduleBuilderApi->metadataOptions($req, $ctx),
            (bool) preg_match('#^/api/v1/system/module-builder/schema/(\d+)$#', $path, $m) && $method === 'GET'
                => $this->moduleBuilderApi->schema((int) $m[1], $req, $ctx),
            $path === '/api/v1/system/module-builder/suggest-field' && $method === 'POST'
                => $this->moduleBuilderApi->suggestField($req, $ctx),
            $path === '/api/v1/system/module-builder/create' && $method === 'POST'
                => $this->moduleBuilderApi->create($req, $ctx),
            (bool) preg_match('#^/api/v1/system/module-builder/update/(\d+)$#', $path, $m)
                && in_array($method, ['PUT', 'PATCH', 'POST'], true)
                => $this->moduleBuilderApi->update((int) $m[1], $req, $ctx),
            (bool) preg_match('#^/api/v1/system/module-builder/(\d+)$#', $path, $m) && $method === 'DELETE'
                => $this->moduleBuilderApi->delete((int) $m[1], $req, $ctx),
            default => null,
        };
    }

    private function canAccessModuleBuilder(string $path, string $method, PermissionContext $ctx): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }
        $requiredAction = match (true) {
            $path === '/api/v1/system/module-builder/create' && $method === 'POST' => 'create',
            (bool) preg_match('#^/api/v1/system/module-builder/update/\d+$#', $path) => 'edit',
            (bool) preg_match('#^/api/v1/system/module-builder/\d+$#', $path) && $method === 'DELETE' => 'delete',
            default => 'read',
        };

        return $requiredAction === 'read'
            ? ($this->permissionGuard->canView($ctx, 'system_modules', 'system_modules')
                || $this->permissionGuard->canAction($ctx, 'read', 'system_modules'))
            : $this->permissionGuard->canAction($ctx, $requiredAction, 'system_modules');
    }

    private function routeModuleViewDefaultsEndpoints(
        string $path, ServerRequestInterface $req, PermissionContext $ctx,
    ): ?ResponseInterface {
        $pat = '#^/api/v1/system/modules/([a-z0-9_-]+)/([a-z0-9_.-]+)/(view-defaults|user-view-overrides)$#i';
        if ($this->moduleViewDefaultsApi === null || preg_match($pat, $path, $m) !== 1) {
            return null;
        }

        return match ([strtolower($m[3]), $req->getMethod()]) {
            ['view-defaults', 'GET']          => $this->moduleViewDefaultsApi->actionGet($req, $m[1], $m[2], $ctx),
            ['view-defaults', 'PUT']          => $this->moduleViewDefaultsApi->actionSave($req, $m[1], $m[2], $ctx),
            ['user-view-overrides', 'DELETE'] => $this->moduleViewDefaultsApi
                ->actionResetUserOverrides($req, $m[1], $m[2], $ctx),
            default => $this->factory?->createResponse(405),
        };
    }

    private function jsonError(string $message, int $status): ResponseInterface
    {
        $factory = $this->factory ?? new Psr17Factory();

        return (new \App\Shared\Infrastructure\Http\ApiJsonResponder($factory))->error($message, $status);
    }
}
