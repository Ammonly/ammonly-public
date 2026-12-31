<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Presentation\Api\AuditApiController;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Instance\Presentation\Api\InstanceContextApiController;
use App\Core\Layout\Presentation\Api\LayoutApiController;
use App\Core\Settings\Presentation\Api\SettingsApiController;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Presentation\Api\AdminTierContextApiController;
use App\Core\Translation\Presentation\Api\TranslationApiController;
use App\Modules\Panel\Server\About\Presentation\Api\AboutLicensesApiController;
use App\Modules\Panel\Server\About\Presentation\Api\AboutRequirementsApiController;
use App\Modules\Panel\System\Menu\Presentation\Api\MenuApiController;
use App\Modules\Workspace\Start\Users\Presentation\Api\AuthApiController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Handles REST API routing for System, Operations, Administration, Communication, and User Account endpoints.
 *
 * Enforces fail-closed CBAC via injected PermissionGuard (zero bare `new PermissionGuard()`)
 * and strict HTTP verb enforcement on mutating auth/settings endpoints.
 *
 * @package App\Core\Api\Presentation\Group
 */
final readonly class SystemApiRouteGroup
{
    private const string PATH_SETTINGS = '/api/v1/settings';

    private ResponseFactoryInterface $factory;
    private SystemAdministrationApiRouteGroup $administrationGroup;
    private SystemCommunicationApiRouteGroup $communicationGroup;
    private SystemOperationsApiRouteGroup $operationsGroup;
    private SystemSsoAndMfaApiRouteGroup $ssoAndMfaGroup;
    private UserAccountApiRouteGroup $userAccountGroup;
    private AiCopilotApiRouteGroup $aiCopilotGroup;
    private ?AboutLicensesApiController $aboutApi;
    private ?AboutRequirementsApiController $aboutRequirementsApi;
    private ?LayoutApiController $layoutApi;
    private ?InstanceContextApiController $instanceContextApi;
    private AdminTierContextApiController $adminTierContextApi;
    private ?PermissionGuard $permissionGuard;

    public function __construct(
        private ?AuthApiController $authApi = null,
        private ?MenuApiController $menuApi = null,
        private ?TranslationApiController $transApi = null,
        private ?SettingsApiController $settingsApi = null,
        private ?AuditApiController $auditApi = null,
        ?ResponseFactoryInterface $factory = null,
        mixed ...$extraApis
    ) {
        $this->factory = $factory ?? new Psr17Factory();
        $this->aboutApi = $extraApis['aboutApi'] ?? null;
        $this->aboutRequirementsApi = $extraApis['aboutRequirementsApi'] ?? null;
        $this->layoutApi = $extraApis['layoutApi'] ?? null;
        $this->instanceContextApi = $extraApis['instanceContextApi'] ?? null;
        $tierCtxApi = $extraApis['adminTierContextApi'] ?? null;
        $this->adminTierContextApi = $tierCtxApi instanceof AdminTierContextApiController
            ? $tierCtxApi
            : new AdminTierContextApiController($this->factory);
        $this->permissionGuard = ($extraApis['permissionGuard'] ?? null) instanceof PermissionGuard
            ? $extraApis['permissionGuard']
            : null;

        $this->userAccountGroup = new UserAccountApiRouteGroup(
            $extraApis['preferencesApi'] ?? null,
            $extraApis['userProfileApi'] ?? null,
            $extraApis['davDeviceApi'] ?? null,
            $extraApis['mfaApi'] ?? null,
            $extraApis['browserExtensionApi'] ?? null,
            $this->factory,
            $extraApis['userTasksApi'] ?? null,
            $extraApis['userNotificationsApi'] ?? null
        );
        $this->administrationGroup = new SystemAdministrationApiRouteGroup(
            $extraApis['structureApi'] ?? null,
            $extraApis['accessApi'] ?? null,
            $extraApis['profileApi'] ?? null,
            $extraApis['searchApi'] ?? null,
            $extraApis['searchSettingsApi'] ?? null,
            $extraApis['moduleBuilderApi'] ?? null,
            $this->factory,
            $this->permissionGuard,
            $extraApis['accessDefinitionApi'] ?? null,
            $extraApis['serverInstancesApi'] ?? null,
            $extraApis['clusterNodeApi'] ?? null,
            $extraApis['sharingPolicyApi'] ?? null,
            $extraApis['viewTemplateImportApi'] ?? null,
            $extraApis['mutationObserver'] ?? null,
            $extraApis['moduleViewDefaultsApi'] ?? null
        );
        $this->communicationGroup = new SystemCommunicationApiRouteGroup(
            $extraApis['webmailApi'] ?? null,
            $extraApis['webmailEventsApi'] ?? null,
            $extraApis['mailApi'] ?? null,
            $extraApis['cronApi'] ?? null,
            $this->factory,
            $this->permissionGuard
        );
        $this->operationsGroup = new SystemOperationsApiRouteGroup(
            $extraApis['commentsApi'] ?? null,
            $extraApis['workflowApi'] ?? null,
            $extraApis['mapApi'] ?? null,
            $extraApis['pdfApi'] ?? null,
            $extraApis['dashboardApi'] ?? null,
            $this->factory,
            $this->permissionGuard
        );
        $this->ssoAndMfaGroup = new SystemSsoAndMfaApiRouteGroup(
            $extraApis['mfaApi'] ?? null,
            $extraApis['webAuthnApi'] ?? null,
            $extraApis['ssoProviderAdminApi'] ?? null,
            $this->factory,
            $extraApis['sudoApi'] ?? null
        );
        $this->aiCopilotGroup = new AiCopilotApiRouteGroup(
            $extraApis['aiCopilotApi'] ?? null,
            $this->factory,
            $extraApis['integrationsDiagnosticApi'] ?? null,
            $extraApis['mcpApi'] ?? null,
            $extraApis['tinyAsrAdminApi'] ?? null
        );
    }

    /** Routes system and administration requests. */
    public function route(string $path, ServerRequestInterface $req, PermissionContext $ctx): ?ResponseInterface
    {
        return $this->aiCopilotGroup->route($path, $req, $ctx)
            ?? $this->administrationGroup->route($path, $req, $ctx)
            ?? $this->ssoAndMfaGroup->route($path, $req, $ctx)
            ?? $this->routeCoreEndpoints($path, $req, $ctx)
            ?? $this->communicationGroup->route($path, $req, $ctx)
            ?? $this->operationsGroup->route($path, $req, $ctx);
    }

    private function routeCoreEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $context,
    ): ?ResponseInterface {
        if (str_starts_with($path, self::PATH_SETTINGS) && !$this->canManageSettings($context)) {
            return $this->jsonError('Access denied: insufficient permissions to manage system settings.', 403);
        }

        if ($path === '/api/v1/about/requirements' && !$this->canAccessSystemRequirements($context)) {
            return $this->jsonError('Access denied: insufficient permissions to view system requirements.', 403);
        }

        return $this->routeSystemGeneralEndpoints($path, $req, $context)
            ?? $this->routeAuditAndContextEndpoints($path, $req, $context)
            ?? $this->userAccountGroup->route($path, $req, $context);
    }

    private function canManageSettings(PermissionContext $context): bool
    {
        return $this->permissionGuard !== null
            && ($this->permissionGuard->canView($context, 'system.settings', 'system')
                || $this->permissionGuard->canView($context, 'settings_parameters', 'panel'));
    }

    private function canAccessSystemRequirements(PermissionContext $context): bool
    {
        $actorTier = AppTier::tryFromTierId($context->actorTierId) ?? AppTier::panel();
        if (!$context->isAuthenticated() || !$actorTier->isControlPlane() || $this->permissionGuard === null) {
            return false;
        }

        return $this->permissionGuard->canView($context, 'about_requirements')
            || $this->permissionGuard->canView($context, 'system.settings', 'system')
            || $this->permissionGuard->canTool($context, 'system_settings');
    }

    private function routeSystemGeneralEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $context,
    ): ?ResponseInterface {
        return $this->routeAuthAndMenuEndpoints($path, $req, $context)
            ?? $this->routeTranslationAndSettingsEndpoints($path, $req, $context);
    }

    private function routeAuthAndMenuEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $context,
    ): ?ResponseInterface {
        $method = $req->getMethod();

        return match (true) {
            $path === '/api/v1/auth/logout'
                => $method === 'POST'
                    ? ($this->authApi?->logout($req) ?? $this->factory->createResponse(404))
                    : $this->factory->createResponse(405),
            $path === '/api/v1/auth/session-status'
                => $method === 'GET'
                    ? ($this->authApi?->sessionStatus($req) ?? $this->factory->createResponse(404))
                    : $this->factory->createResponse(405),
            $path === '/api/v1/auth/session-keepalive'
                => $method === 'POST'
                    ? ($this->authApi?->sessionKeepalive($req) ?? $this->factory->createResponse(404))
                    : $this->factory->createResponse(405),
            $path === '/api/v1/auth/me' && $method === 'GET'
                => $this->authApi?->me($req) ?? $this->factory->createResponse(404),
            $path === '/api/v1/menu/tree'
                => $this->menuApi?->tree($req) ?? $this->factory->createResponse(404),
            $path === '/api/v1/menu/manage-tree'
                => $this->menuApi?->manageTree($req, $context) ?? $this->factory->createResponse(404),
            $path === '/api/v1/menu/items' && $method === 'POST'
                => $this->menuApi?->createItem($req, $context) ?? $this->factory->createResponse(404),
            $path === '/api/v1/menu/reorder' && $method === 'POST'
                => $this->menuApi?->reorder($req, $context) ?? $this->factory->createResponse(404),
            (bool) preg_match('#^/api/v1/menu/items/(\d+)(/move)?$#', $path, $m)
                => $this->dispatchMenuItemEndpoint($req, (int) $m[1], $m[2] ?? '', $method, $context),
            default => null,
        };
    }

    private function dispatchMenuItemEndpoint(
        ServerRequestInterface $req,
        int $itemId,
        string $suffix,
        string $method,
        PermissionContext $context,
    ): ?ResponseInterface {
        return match ([$suffix, $method]) {
            ['', 'PUT']       => $this->menuApi?->updateItem($req, $itemId, $context)
                ?? $this->factory->createResponse(404),
            ['', 'DELETE']    => $this->menuApi?->deleteItem($itemId, $context, $req)
                ?? $this->factory->createResponse(404),
            ['/move', 'POST'] => $this->menuApi?->moveItem($req, $itemId, $context)
                ?? $this->factory->createResponse(404),
            default           => null,
        };
    }

    private function routeTranslationAndSettingsEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $context,
    ): ?ResponseInterface {
        return match (true) {
            $path === '/api/v1/languages'
                => $this->transApi?->activeLanguages($req) ?? $this->factory->createResponse(404),
            (bool) preg_match('#^/api/v1/translations/(\w{1,64})$#', $path, $m)
                => $this->transApi?->categoryMessages($req, $m[1]) ?? $this->factory->createResponse(404),
            $path === self::PATH_SETTINGS
                => $req->getMethod() === 'GET'
                    ? ($this->settingsApi?->list($req, $context, $this->permissionGuard)
                        ?? $this->factory->createResponse(404))
                    : $this->factory->createResponse(405),
            $path === '/api/v1/settings/catalog' && $req->getMethod() === 'GET'
                => $this->settingsApi?->catalog($req, $context, $this->permissionGuard)
                    ?? $this->factory->createResponse(404),
            (bool) preg_match('#^/api/v1/settings/([a-zA-Z0-9_.-]+)$#', $path, $m)
                => $this->dispatchSettingItem($req, $m[1], $context),
            $path === '/api/v1/about/licenses'
                => $this->aboutApi?->index($req) ?? $this->factory->createResponse(404),
            $path === '/api/v1/about/requirements'
                => $this->aboutRequirementsApi?->index($req) ?? $this->factory->createResponse(404),
            default => null,
        };
    }

    private function dispatchSettingItem(
        ServerRequestInterface $req,
        string $key,
        PermissionContext $context,
    ): ResponseInterface {
        return match ($req->getMethod()) {
            'PUT'   => $this->settingsApi?->update($req, $key, $context, $this->permissionGuard)
                ?? $this->factory->createResponse(404),
            'GET'   => $this->settingsApi?->get($key, $req, $context, $this->permissionGuard)
                ?? $this->factory->createResponse(404),
            default => $this->factory->createResponse(405),
        };
    }

    private function routeAuditAndContextEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $context,
    ): ?ResponseInterface {
        $guardError = $this->checkAuditOrContextAccessError($path, $context);
        if ($guardError !== null) {
            return $guardError;
        }

        return match (true) {
            (bool) preg_match('#^/api/v1/layout/positions/([a-zA-Z0-9_-]+)$#', $path, $m)
                => $this->layoutApi?->positionBlocks($req, $m[1], $context) ?? $this->factory->createResponse(404),
            $path === '/api/v1/audit/integrity'
                => $this->auditApi?->actionVerifyIntegrity($req) ?? $this->factory->createResponse(404),
            $path === '/api/v1/audit/security-events'
                => $this->auditApi?->actionListSecurityEvents($req) ?? $this->factory->createResponse(404),
            $path === '/api/v1/audit/prune' && $req->getMethod() === 'POST'
                => $this->auditApi?->actionPrune($req) ?? $this->factory->createResponse(404),
            $path === self::ROUTE_BACKFILL_GEOIP
                => $req->getMethod() === 'POST'
                    ? ($this->auditApi?->actionBackfillGeoIp($req) ?? $this->factory->createResponse(404))
                    : $this->factory->createResponse(405),
            ($path === '/api/v1/system/context/list' || $path === '/api/v1/instance-context/list')
                => $this->instanceContextApi?->actionList($req, $context),
            ($path === '/api/v1/system/context/switch' || $path === '/api/v1/instance-context/switch')
                && $req->getMethod() === 'POST'
                => $this->instanceContextApi?->actionSwitch($req, $context),
            $path === '/api/v1/system/tier-context/switch'
                => $req->getMethod() === 'POST'
                    ? $this->adminTierContextApi->actionSwitch($req, $context)
                    : $this->factory->createResponse(405),
            default => null,
        };
    }

    private const string ROUTE_BACKFILL_GEOIP = '/api/v1/system/telemetry/backfill-geoip';

    private function checkAuditOrContextAccessError(string $path, PermissionContext $context): ?ResponseInterface
    {
        if (str_starts_with($path, '/api/v1/audit/') || $path === self::ROUTE_BACKFILL_GEOIP) {
            return $this->checkAuditAccessError($path, $context);
        }

        $isContextPath = in_array($path, [
            '/api/v1/system/context/list', '/api/v1/instance-context/list',
            '/api/v1/system/context/switch', '/api/v1/instance-context/switch',
        ], true);
        if (!$isContextPath) {
            return null;
        }
        $canContext = $this->permissionGuard !== null
            && ($this->permissionGuard->canTool($context, 'server_instances')
                || $this->permissionGuard->canView($context, 'server_instances')
                || $this->permissionGuard->canTool($context, 'system_settings'));

        return $canContext ? null : $this->jsonError('Access denied to server instances context.', 403);
    }

    private function checkAuditAccessError(string $path, PermissionContext $context): ?ResponseInterface
    {
        if ($this->permissionGuard === null) {
            return $this->jsonError('Access denied to audit logs.', 403);
        }
        [$permitted, $denyMsg] = match ($path) {
            '/api/v1/audit/prune' => [
                $this->permissionGuard->canAction($context, 'prune', 'audit')
                    || $this->permissionGuard->canTool($context, 'system_audit'),
                'Access denied to prune audit logs.',
            ],
            self::ROUTE_BACKFILL_GEOIP => [
                $this->permissionGuard->canAction($context, 'prune', 'audit')
                    || $this->permissionGuard->canTool($context, 'system_audit')
                    || $this->permissionGuard->canView($context, 'logs_auth')
                    || $this->permissionGuard->canView($context, 'system.audit_log'),
                'Access denied to telemetry GeoIP backfill.',
            ],
            default => [
                $this->permissionGuard->canView($context, 'system.audit_log')
                    || $this->permissionGuard->canTool($context, 'system_audit'),
                'Access denied to audit logs.',
            ],
        };

        return $permitted ? null : $this->jsonError($denyMsg, 403);
    }

    private function jsonError(string $message, int $status): ResponseInterface
    {
        return (new \App\Shared\Infrastructure\Http\ApiJsonResponder($this->factory))->error($message, $status);
    }
}
