<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\DTO\RecordStateTransitionDto;
use App\Core\Api\Factory\EngineSubControllerFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Api\AvatarApiController;
use App\Core\Engine\Presentation\Api\CentralEngineActionApiController;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Engine\Presentation\Api\FilterColumnsApiController;
use App\Core\Engine\Presentation\Api\GridWidgetApiController;
use App\Core\Engine\Presentation\Api\MediaUploadApiControllerInterface;
use App\Core\Engine\Presentation\Api\PicklistValuesApiController;
use App\Core\Engine\Presentation\Api\RecordPasswordApiController;
use App\Core\Sync\Vault\Application\Security\OnDemandEngineApiGuard;
use App\Modules\Panel\Automation\Checklist\Presentation\Api\ChecklistApiController;
use App\Modules\Panel\Identity\Structure\Presentation\Api\OwnershipApiController;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Handles REST API routing for Central Engine, Gantt, Kanban, Documents, and Inventory.
 *
 * Delegates PDO-backed sub-controller construction to EngineSubControllerFactory and validates
 * record lifecycle state transitions strictly via RecordStateTransitionDto.
 *
 * @package App\Core\Api\Presentation\Group
 */
final readonly class EngineApiRouteGroup
{
    private ResponseFactoryInterface $factory;
    private EngineFeatureApiRouteGroup $featureRouteGroup;
    private EngineWidgetApiRouteGroup $widgetRouteGroup;
    private EngineCatalogAndExchangeRouteGroup $catalogAndExchangeGroup;
    private EngineExtendedSubActionRouter $extendedSubActionRouter;
    private RecordPasswordApiController $passwordApi;
    private AvatarApiController $avatarApi;
    private ?FilterColumnsApiController $filterColumnsApi;
    private ?ChecklistApiController $checklistApi;
    private ?PermissionGuard $permissionGuard;
    private RequestValidationService $validationService;

    public function __construct(
        private ?CentralEngineApiController $engineApi = null,
        ?GridWidgetApiController $gridWidgetApi = null,
        ?PicklistValuesApiController $picklistValuesApi = null,
        ?ResponseFactoryInterface $factory = null,
        private ?OwnershipApiController $ownershipApi = null,
        private ?MediaUploadApiControllerInterface $mediaUploadApi = null,
        mixed ...$extraApis
    ) {
        $this->factory = $factory ?? new Psr17Factory();
        $widgetManagementApi = $extraApis['widgetManagementApi']
            ?? ($extraApis['gridWidgetManagementApi'] ?? null);
        $this->widgetRouteGroup = new EngineWidgetApiRouteGroup($widgetManagementApi, $gridWidgetApi, $this->factory);
        $this->catalogAndExchangeGroup = new EngineCatalogAndExchangeRouteGroup(
            $picklistValuesApi,
            $extraApis['languageTranslationsApi'] ?? null,
            $extraApis['dataExchangeApi'] ?? null,
            $this->factory
        );
        $this->filterColumnsApi = $extraApis['filterColumnsApi'] ?? null;
        $this->checklistApi = $extraApis['checklistApi']
            ?? ChecklistApiController::fromEngineApi($this->engineApi, $this->factory);
        $explicitGuard = ($extraApis['permissionGuard'] ?? null) instanceof PermissionGuard
            ? $extraApis['permissionGuard']
            : null;
        $permissionGuard = $explicitGuard ?? ($this->engineApi instanceof CentralEngineApiController
            ? $this->engineApi->getCrudService()->getPermissionGuard()
            : null);
        $this->permissionGuard = $permissionGuard;
        $this->validationService = ($extraApis['validationService'] ?? null) instanceof RequestValidationService
            ? $extraApis['validationService']
            : new RequestValidationService();
        $this->passwordApi = $extraApis['passwordApi'] ?? EngineSubControllerFactory::createPasswordApi(
            $this->engineApi,
            $this->factory,
            $permissionGuard,
            $extraApis['session'] ?? null
        );
        $this->avatarApi = $extraApis['avatarApi'] ?? EngineSubControllerFactory::createAvatarApi(
            $this->engineApi,
            $this->factory,
            $permissionGuard
        );
        $tagValuesApi = $extraApis['tagValuesApi'] ?? EngineSubControllerFactory::createTagValuesApi(
            $this->engineApi,
            $this->factory,
            $permissionGuard
        );
        $this->featureRouteGroup = $extraApis['featureRouteGroup'] ?? new EngineFeatureApiRouteGroup(
            $extraApis['kanbanApi'] ?? null,
            $extraApis['ganttApi'] ?? null,
            $extraApis['documentApi'] ?? null,
            $extraApis['inventoryFieldsApi'] ?? null,
            $extraApis['inventoryItemsApi'] ?? null,
            $this->factory,
            $tagValuesApi,
            $permissionGuard
        );
        $domainActionApi = ($extraApis['domainActionApi'] ?? null) instanceof CentralEngineActionApiController
            ? $extraApis['domainActionApi']
            : null;
        $this->extendedSubActionRouter = new EngineExtendedSubActionRouter(
            $this->engineApi,
            $this->factory,
            $domainActionApi,
            $permissionGuard
        );
    }

    /** Routes engine and related feature requests. */
    public function route(string $path, ServerRequestInterface $req, PermissionContext $ctx): ?ResponseInterface
    {
        return $this->routeEngineEndpoints($path, $req, $ctx) ?? $this->featureRouteGroup->route($path, $req, $ctx);
    }

    private function routeEngineEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        return $this->routeAvatarAndMediaEndpoints($path, $req, $ctx)
            ?? $this->widgetRouteGroup->route($path, $req, $ctx)
            ?? $this->checklistApi?->tryDispatch($path, $req, $ctx)
            ?? $this->catalogAndExchangeGroup->route($path, $req, $ctx)
            ?? $this->routeModuleRecordEndpoints($path, $req, $ctx);
    }

    private function routeAvatarAndMediaEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if (!in_array($path, [
            '/api/v1/engine/uitypes',
            '/api/v1/engine/ownership/autocomplete',
            '/api/v1/engine/shared-emails/autocomplete',
            '/api/v1/engine/avatar/catalog',
            '/api/v1/engine/avatar/generate',
            '/api/v1/engine/avatar/upload',
            '/api/v1/engine/media/upload',
        ], true)) {
            return null;
        }
        if ($ctx->actorUserId <= 0) {
            return $this->jsonError('Authentication required.', 401);
        }

        return match (true) {
            $path === '/api/v1/engine/uitypes'
                => $req->getMethod() === 'GET' ? $this->jsonUiTypesCatalog() : $this->methodNotAllowed('GET', $req),
            $path === '/api/v1/engine/ownership/autocomplete'
                => $this->ownershipApi?->autocomplete($req, $ctx) ?? $this->notFound($req),
            $path === '/api/v1/engine/shared-emails/autocomplete'
                => $req->getMethod() === 'GET'
                    ? EngineSubControllerFactory::createSharedEmailsApi(
                        $this->engineApi,
                        $this->factory,
                        $this->permissionGuard
                    )->autocomplete($req, $ctx)
                    : $this->methodNotAllowed('GET', $req),
            $path === '/api/v1/engine/avatar/catalog' && $req->getMethod() === 'GET'
                => $this->avatarApi->getCatalog($req, $ctx),
            $path === '/api/v1/engine/avatar/generate' && $req->getMethod() === 'POST'
                => $this->avatarApi->generateAvatar($req, $ctx),
            $path === '/api/v1/engine/avatar/upload' && $req->getMethod() === 'POST'
                => $this->avatarApi->uploadPhoto($req, $ctx),
            $path === '/api/v1/engine/media/upload' && $req->getMethod() === 'POST'
                => $this->mediaUploadApi?->actionUpload($req, $ctx) ?? $this->notFound($req),
            default => null,
        };
    }

    private function jsonUiTypesCatalog(): ResponseInterface
    {
        $rows = EngineSubControllerFactory::loadUiTypeCatalog($this->engineApi);

        return (new ApiJsonResponder($this->factory))->success($rows);
    }

    private function routeModuleRecordEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if (preg_match('#^/api/v1/engine/([a-z0-9_]+)(?:/|$)#', $path, $modMatch) === 1) {
            $pdo = EngineSubControllerFactory::extractPdo($this->engineApi);
            $blocked = OnDemandEngineApiGuard::guardIfBlocked($modMatch[1], $req, $ctx, $pdo, $this->factory);
            if ($blocked !== null) {
                return $blocked;
            }
        }

        $filterRegex = '#^/api/v1/engine/([a-z0-9_]+)/filters/(\d+)/'
            . '(columns/reset|columns|columns-modal|cards/reset|cards|cards-modal)$#';

        return match (true) {
            (bool) preg_match('#^/api/v1/engine/([a-z0-9_]+)/filters/save-from-columns$#', $path, $m)
                => $req->getMethod() === 'POST'
                    ? (EngineSubControllerFactory::createFilterSaveFromColumnsApi(
                        $this->engineApi, $this->factory, $this->permissionGuard
                    )?->actionCreate($req, $m[1], $ctx) ?? $this->notFound($req))
                    : $this->methodNotAllowed('POST', $req),
            (bool) preg_match($filterRegex, $path, $m)
                => $this->dispatchFilterColumnAction($req, $m[1], (int) $m[2], $m[3], $ctx),
            (bool) preg_match('#^/api/v1/engine/([a-z0-9_]+)/(\d+)/([a-z-]+)$#', $path, $m)
                => $this->dispatchRecordSubAction($req, $m[1], (int) $m[2], $m[3], $ctx),
            (bool) preg_match('#^/api/v1/engine/([a-z0-9_]+)/([a-z-]+)$#', $path, $m)
                => $this->dispatchModuleSubAction($req, $m[1], $m[2], $ctx),
            default => $this->dispatchCrudEndpoint($path, $req, $ctx),
        };
    }

    private function dispatchFilterColumnAction(
        ServerRequestInterface $req,
        string $mod,
        int $filterId,
        string $sub,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        $cardsApi = $this->filterColumnsApi?->getCardConfigController();

        return match ([$sub, $req->getMethod()]) {
            ['columns/reset', 'POST'] => $this->filterColumnsApi?->actionReset($req, $mod, $filterId, $ctx)
                ?? $this->notFound($req),
            ['columns', 'POST']       => $this->filterColumnsApi?->actionSave($req, $mod, $filterId, $ctx)
                ?? $this->notFound($req),
            ['columns-modal', 'GET']  => $this->filterColumnsApi?->actionModal($req, $mod, $filterId, $ctx)
                ?? $this->notFound($req),
            ['cards/reset', 'POST']   => $cardsApi?->actionReset($req, $mod, $filterId, $ctx)
                ?? $this->notFound($req),
            ['cards', 'POST']         => $cardsApi?->actionSave($req, $mod, $filterId, $ctx)
                ?? $this->notFound($req),
            ['cards-modal', 'GET']    => $cardsApi?->actionModal($req, $mod, $filterId, $ctx)
                ?? $this->notFound($req),
            default                   => null,
        };
    }

    private function dispatchModuleSubAction(
        ServerRequestInterface $req,
        string $mod,
        string $action,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        $isPost = $req->getMethod() === 'POST';

        return match (true) {
            $action === 'list'                 => $this->engineApi?->actionList($req, $mod, $ctx)
                ?? $this->notFound($req),
            $action === 'calendar-events'      => $this->engineApi?->actionCalendarEvents($req, $mod, $ctx)
                ?? $this->notFound($req),
            $action === 'calendar-users'       => $this->engineApi?->actionCalendarUsers($req, $mod, $ctx)
                ?? $this->notFound($req),
            $action === 'bulk-actions'         => $this->engineApi?->actionBulkActionsList($mod, $ctx)
                ?? $this->notFound($req),
            $action === 'bulk-editable-fields' => $this->engineApi?->actionBulkEditableFields($mod, $ctx)
                ?? $this->notFound($req),
            $action === 'bulk-action' && $isPost => $this->engineApi?->actionBulkAction($req, $mod, $ctx)
                ?? $this->notFound($req),
            $action === 'relation-options'     => $this->engineApi?->actionRelationOptions($req, $mod, $ctx)
                ?? $this->notFound($req),
            $action === 'fields'               => $this->engineApi?->actionFields($mod, $ctx, $req)
                ?? $this->notFound($req),
            $action === 'schema'               => $this->engineApi?->actionSchema($mod, $ctx, $req)
                ?? $this->notFound($req),
            $action === 'check-password' && $isPost => $this->passwordApi->actionCheckPassword($req, $mod, 0, $ctx),
            default => $this->extendedSubActionRouter->routeModuleSubAction($req, $mod, $action, $ctx),
        };
    }

    private function dispatchRecordSubAction(
        ServerRequestInterface $req,
        string $mod,
        int $id,
        string $action,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        $isPost = $req->getMethod() === 'POST';

        return match (true) {
            $action === 'navigation'        => $this->engineApi?->actionNavigation($req, $mod, $id, $ctx)
                ?? $this->notFound($req),
            $action === 'timeline'          => $this->engineApi?->actionTimeline($mod, $id, $ctx, $req)
                ?? $this->notFound($req),
            $action === 'calendar-events'   => $this->engineApi?->actionRelatedCalendarEvents($req, $mod, $id, $ctx)
                ?? $this->notFound($req),
            $action === 'work-time-records' => $this->engineApi?->actionRelatedWorkTime($req, $mod, $id, $ctx)
                ?? $this->notFound($req),
            $action === 'hierarchy'         => $this->engineApi?->actionHierarchy($mod, $id, $ctx, $req)
                ?? $this->notFound($req),
            $action === 'favorite' && $isPost => $this->engineApi?->actionToggleFavorite($mod, $id, $ctx)
                ?? $this->notFound($req),
            $action === 'pin' && $isPost    => $this->engineApi?->actionTogglePin($mod, $id, $ctx)
                ?? $this->notFound($req),
            ($action === 'state' && $req->getMethod() === 'PATCH')
                || ($action === 'status' && $req->getMethod() === 'PUT')
                => $this->dispatchRecordStateTransition($req, $mod, $id, $ctx),
            $action === 'check-password' && $isPost  => $this->passwordApi->actionCheckPassword($req, $mod, $id, $ctx),
            $action === 'change-password' && $isPost => $this->passwordApi->actionChangePassword($req, $mod, $id, $ctx),
            default => $this->extendedSubActionRouter->routeRecordSubAction($req, $mod, $id, $action, $ctx),
        };
    }

    private function dispatchCrudEndpoint(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if (preg_match('#^/api/v1/engine/([a-z0-9_]+)/(\d+)$#', $path, $m)) {
            return match ($req->getMethod()) {
                'GET'    => $this->engineApi?->actionRead($m[1], (int) $m[2], $ctx, $req)
                    ?? $this->notFound($req),
                'PUT'    => $this->engineApi?->actionUpdate($req, $m[1], (int) $m[2], $ctx)
                    ?? $this->notFound($req),
                'DELETE' => $this->engineApi?->actionDelete($m[1], (int) $m[2], $ctx, $req)
                    ?? $this->notFound($req),
                default  => $this->methodNotAllowed('GET, PUT, DELETE', $req),
            };
        }

        if (preg_match('#^/api/v1/engine/([a-z0-9_]+)$#', $path, $m)) {
            return match ($req->getMethod()) {
                'GET'    => $this->engineApi?->actionList($req, $m[1], $ctx) ?? $this->notFound($req),
                'POST'   => $this->engineApi?->actionCreate($req, $m[1], $ctx) ?? $this->notFound($req),
                default  => $this->methodNotAllowed('GET, POST', $req),
            };
        }

        return $this->extendedSubActionRouter->routeDomainActionEndpoint($path, $req, $ctx);
    }

    private function dispatchRecordStateTransition(
        ServerRequestInterface $req,
        string $mod,
        int $id,
        PermissionContext $ctx,
    ): ResponseInterface {
        $validation = $this->validationService->validateRequest($req, RecordStateTransitionDto::class);
        $dto = $validation->dto;
        $status = ($validation->isValid() && $dto instanceof RecordStateTransitionDto) ? $dto->resolveState() : null;
        if ($status === null) {
            return $this->jsonError('Invalid special_access state (expected integer 0..3).', 422, $req);
        }

        return $this->engineApi?->actionStatus($mod, $id, $status, $ctx, $req) ?? $this->notFound($req);
    }

    private function notFound(?ServerRequestInterface $req = null): ResponseInterface
    {
        return (new ApiJsonResponder($this->factory))->error('Resource not found.', 404, null, 'NOT_FOUND', $req);
    }

    private function methodNotAllowed(string $allow, ?ServerRequestInterface $req = null): ResponseInterface
    {
        return (new ApiJsonResponder($this->factory))
            ->error('Method not allowed.', 405, null, 'METHOD_NOT_ALLOWED', $req)
            ->withHeader('Allow', $allow);
    }

    private function jsonError(string $message, int $status, ?ServerRequestInterface $req = null): ResponseInterface
    {
        return (new ApiJsonResponder($this->factory))->error($message, $status, null, null, $req);
    }
}
