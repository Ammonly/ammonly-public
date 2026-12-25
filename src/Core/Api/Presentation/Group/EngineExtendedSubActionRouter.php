<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Factory\ApiControlPlaneServiceFactory;
use App\Core\Api\Factory\EngineSubControllerFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Api\CentralEngineActionApiController;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Integrations\Application\Service\EntityRegistryLookupService;
use App\Modules\Shop\Pages\Application\Service\ContentVersionManagerService;
use App\Modules\Shop\Pages\Infrastructure\Repository\SqlContentVersionRepository;
use App\Modules\Shop\Pages\Presentation\Api\ContentVersionsApiController;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Routes extended Central Engine module & record sub-actions:
 * Live Activity Stream, `@mention` Quick Notes, GTD Follow-up Cadence,
 * Zero-Hardcoding Company Registry Lookup, and Single-Record Duplicate Detection & Merge.
 *
 * Delegates all PDO-backed controller assembly to Infrastructure factories with fail-closed CBAC.
 *
 * @package App\Core\Api\Presentation\Group
 */
final readonly class EngineExtendedSubActionRouter
{
    public function __construct(
        private ?CentralEngineApiController $engineApi,
        private ResponseFactoryInterface $factory,
        private ?CentralEngineActionApiController $domainActionApi = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    public function routeDomainActionEndpoint(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        $isPost = $req->getMethod() === 'POST';
        $response = null;
        if (preg_match('#^/api/v1/engine/(\w+)/(\d+)/actions/([\w-]+)$#', $path, $m) === 1) {
            $response = $isPost
                ? $this->dispatchSingleDomainAction($req, $m[1], (int) $m[2], $m[3], $ctx)
                : $this->factory->createResponse(405);
        } elseif (preg_match('#^/api/v1/engine/(\w+)/bulk-actions/([\w-]+)$#', $path, $m) === 1) {
            $response = $isPost
                ? $this->dispatchBulkDomainAction($req, $m[1], $m[2], $ctx)
                : $this->factory->createResponse(405);
        } elseif (
            preg_match('#^/api/v1/engine/([a-z0-9_]+)/record-views/([a-z0-9_-]+)/(blocks|preferences)$#', $path, $m)
        ) {
            $ctrl = EngineSubControllerFactory::createRecordViewBlockPreferencesApi(
                $this->engineApi,
                $this->resolveRequestPrefix($req, $ctx),
                $this->factory,
                $this->resolveGuard()
            );
            $response = match ([$m[3], $req->getMethod()]) {
                ['blocks', 'GET']         => $ctrl->actionListBlocks($req, $m[1], $m[2], $ctx),
                ['preferences', 'PUT']    => $ctrl->actionSavePreferences($req, $m[1], $m[2], $ctx),
                ['preferences', 'DELETE'] => $ctrl->actionResetPreferences($req, $m[1], $m[2], $ctx),
                default                   => $this->factory->createResponse(405),
            };
        }

        return $response;
    }

    public function routeModuleSubAction(
        ServerRequestInterface $req,
        string $mod,
        string $action,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        $prefix = $this->resolveRequestPrefix($req, $ctx);
        $guard = $this->resolveGuard();
        $method = $req->getMethod();

        return match (true) {
            $action === 'registry-lookup' && $method === 'GET' =>
                EngineSubControllerFactory::createRegistryDuplicateApi(
                    $this->engineApi,
                    $prefix,
                    $this->factory,
                    $guard
                )->actionRegistryLookup($req, $mod, $ctx),
            $action === 'duplicates-preview' && $method === 'POST' =>
                EngineSubControllerFactory::createRegistryDuplicateApi(
                    $this->engineApi,
                    $prefix,
                    $this->factory,
                    $guard
                )->actionPreviewDuplicates($req, $mod, $ctx, $prefix),
            $action === 'suspected-duplicates' && $method === 'GET' =>
                EngineSubControllerFactory::createRegistryDuplicateApi(
                    $this->engineApi,
                    $prefix,
                    $this->factory,
                    $guard
                )->actionSuspectedDuplicates($req, $mod, $ctx, $prefix),
            $action === 'process-analytics' && $method === 'GET' =>
                EngineSubControllerFactory::createProcessAnalyticsApi(
                    $this->engineApi,
                    $prefix,
                    $this->factory,
                    $guard
                )->actionAnalytics($mod, $ctx, $prefix),
            default => null,
        };
    }

    public function routeRecordSubAction(
        ServerRequestInterface $req,
        string $mod,
        int $id,
        string $action,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        $method = $req->getMethod();
        $prefix = $this->resolveRequestPrefix($req, $ctx);
        $guard = $this->resolveGuard();

        return match (true) {
            $action === 'activity-stream' && $method === 'GET'
                => EngineSubControllerFactory::createRecordActivityApi(
                    $this->engineApi, $prefix, $this->factory, $guard
                )->actionActivityStream($req, $mod, $id, $ctx, $prefix),
            $action === 'quick-note' && $method === 'POST'
                => EngineSubControllerFactory::createRecordActivityApi(
                    $this->engineApi, $prefix, $this->factory, $guard
                )->actionPostQuickNote($req, $mod, $id, $ctx, $prefix),
            $action === 'mark-timeline-read' && $method === 'POST'
                => EngineSubControllerFactory::createRecordActivityApi(
                    $this->engineApi, $prefix, $this->factory, $guard
                )->actionMarkTimelineRead($req, $mod, $id, $ctx, $prefix),
            $mod === 'calendar' && $action === 'complete-and-followup' && $method === 'POST'
                => EngineSubControllerFactory::createRecordActivityApi(
                    $this->engineApi, $prefix, $this->factory, $guard
                )->actionCompleteAndFollowup($req, $id, $ctx, $prefix),
            $mod === 'calendar' && $action === 'reschedule' && $method === 'POST'
                => EngineSubControllerFactory::createRecordActivityApi(
                    $this->engineApi, $prefix, $this->factory, $guard
                )->actionRescheduleCalendar($req, $id, $ctx, $prefix),
            $action === 'duplicates' && $method === 'GET'
                => EngineSubControllerFactory::createRegistryDuplicateApi(
                    $this->engineApi, $prefix, $this->factory, $guard
                )->actionDetectDuplicates($mod, $id, $ctx, $prefix),
            $action === 'merge' && $method === 'POST'
                => $this->dispatchRecordMerge($req, $mod, $id, $ctx, $prefix),
            $action === 'content-versions' && $method === 'GET'
                => $this->dispatchContentVersions($req, $mod, $id, $ctx, $prefix, false),
            $action === 'content-versions-restore' && $method === 'POST'
                => $this->dispatchContentVersions($req, $mod, $id, $ctx, $prefix, true),
            $action === 'form-stats' && $method === 'GET'
                => $this->dispatchFormStats($req, $mod, $id, $ctx, $prefix),
            default => null,
        };
    }

    private function dispatchFormStats(
        ServerRequestInterface $req,
        string $mod,
        int $id,
        PermissionContext $ctx,
        string $prefix,
    ): ResponseInterface {
        $pdo = $this->engineApi?->getPdo();
        if ($pdo === null || $this->engineApi === null) {
            return $this->factory->createResponse(404);
        }
        $effTier = $this->resolveEffectiveStatsTier($req, $ctx, $prefix);

        return (new \App\Modules\Shop\Forms\Presentation\Api\CmsFormStatsApiController(
            new \App\Core\Cms\Application\Service\CmsFormSubmissionIntakeService(
                new \App\Core\Cms\Infrastructure\Repository\SqlCmsFormSubmissionRepository($pdo, $effTier),
                tier: $effTier
            ),
            $this->engineApi->getCrudService(),
            $this->factory,
            $this->resolveGuard()
        ))->actionStats($req, $mod, $id, $ctx);
    }

    private function resolveEffectiveStatsTier(
        ServerRequestInterface $req,
        PermissionContext $ctx,
        string $prefix,
    ): AppTier {
        $rawTier = \App\Core\Engine\Application\Service\SystemLevelResolver::extractRequestTier($req) ?? '';
        $tierParam = $ctx->actorTierId === 1 ? strtolower(trim($rawTier)) : '';

        return match ($tierParam) {
            'shop', 's'     => AppTier::shop(),
            'crm', 'c'      => AppTier::crm(),
            'helpdesk', 'h' => AppTier::helpdesk(),
            'panel', 'p'    => AppTier::panel(),
            default         => AppTier::fromPrefix($prefix),
        };
    }

    private function dispatchContentVersions(
        ServerRequestInterface $req,
        string $mod,
        int $id,
        PermissionContext $ctx,
        string $prefix,
        bool $isRestore,
    ): ResponseInterface {
        $pdo = $this->engineApi?->getPdo();
        if ($pdo === null || $this->engineApi === null) {
            return $this->factory->createResponse(404);
        }
        $rawTier = \App\Core\Engine\Application\Service\SystemLevelResolver::extractRequestTier($req) ?? '';
        $tierParam = $ctx->actorTierId === 1 ? strtolower(trim($rawTier)) : '';
        $effectivePrefix = match ($tierParam) {
            'shop', 's'     => AppTier::shop()->prefix(),
            'crm', 'c'      => AppTier::crm()->prefix(),
            'helpdesk', 'h' => AppTier::helpdesk()->prefix(),
            'panel', 'p'    => AppTier::panel()->prefix(),
            default         => $prefix,
        };
        $crud = $this->engineApi->getCrudService();
        $controller = new ContentVersionsApiController(
            new ContentVersionManagerService(new SqlContentVersionRepository($pdo, $effectivePrefix), $crud),
            $crud,
            $this->factory,
            $this->resolveGuard()
        );

        return $isRestore
            ? $controller->actionRestore($req, $mod, $id, $ctx)
            : $controller->actionList($req, $mod, $id, $ctx);
    }

    private function dispatchRecordMerge(
        ServerRequestInterface $req,
        string $mod,
        int $id,
        PermissionContext $ctx,
        string $prefix,
    ): ResponseInterface {
        $tableName = '';
        try {
            $meta = $this->engineApi?->getCrudService()->getMetadataRepository()->findModule($mod);
            $tableName = $meta !== null ? $meta->tableName : '';
        } catch (ModuleNotFoundException) {
            $tableName = '';
        }
        if ($tableName === '') {
            return $this->factory->createResponse(404);
        }

        return EngineSubControllerFactory::createRegistryDuplicateApi(
            $this->engineApi,
            $prefix,
            $this->factory,
            $this->resolveGuard()
        )->actionMergeIntoRecord($req, $mod, $id, $tableName, $ctx);
    }

    private function dispatchSingleDomainAction(
        ServerRequestInterface $req,
        string $mod,
        int $id,
        string $action,
        PermissionContext $ctx,
    ): ResponseInterface {
        $controller = $this->resolveDomainActionController();

        return $controller !== null
            ? $controller->executeSingleAction($req, $mod, $id, $action, $ctx)
            : $this->jsonForbidden();
    }

    private function dispatchBulkDomainAction(
        ServerRequestInterface $req,
        string $mod,
        string $action,
        PermissionContext $ctx,
    ): ResponseInterface {
        $controller = $this->resolveDomainActionController();

        return $controller !== null
            ? $controller->executeBulkAction($req, $mod, $action, $ctx)
            : $this->jsonForbidden();
    }

    private function resolveDomainActionController(): ?CentralEngineActionApiController
    {
        if ($this->domainActionApi !== null) {
            return $this->domainActionApi;
        }
        $guard = $this->resolveGuard();
        if ($guard === null) {
            return null;
        }

        return ApiControlPlaneServiceFactory::createDomainActionApi($this->engineApi, $this->factory, $guard)
            ?? new CentralEngineActionApiController($this->factory, $guard, []);
    }

    private function resolveGuard(): ?PermissionGuard
    {
        return $this->permissionGuard ?? ApiControlPlaneServiceFactory::resolvePermissionGuard($this->engineApi);
    }

    private function resolveRequestPrefix(ServerRequestInterface $req, ?PermissionContext $ctx = null): string
    {
        $actorTier = $ctx !== null ? AppTier::tryFromTierId($ctx->actorTierId) : null;
        if ($actorTier !== null && !$actorTier->isControlPlane()) {
            return $actorTier->prefix();
        }
        $extracted = \App\Core\Engine\Application\Service\SystemLevelResolver::extractRequestTier($req) ?? '';
        $reqTier = strtolower(trim($extracted));
        $explicitPrefix = match ($reqTier) {
            'shop', 's'     => AppTier::shop()->prefix(),
            'crm', 'c'      => AppTier::crm()->prefix(),
            'helpdesk', 'h' => AppTier::helpdesk()->prefix(),
            'panel', 'p'    => AppTier::panel()->prefix(),
            default         => null,
        };
        if ($explicitPrefix !== null) {
            return $explicitPrefix;
        }
        $path = $req->getUri()->getPath();

        return (new TierPrefixResolver())->resolvePrefix($path !== '' ? $path : null);
    }

    private function jsonForbidden(): ResponseInterface
    {
        return (new \App\Shared\Infrastructure\Http\ApiJsonResponder($this->factory))
            ->error('Forbidden: PermissionGuard is required for domain actions.', 403);
    }
}
