<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\StepUp\Exception\MfaStepUpRequiredException;
use App\Core\Security\StepUp\Http\MfaStepUpResponseBuilder;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Inner request handler executing after authentication checks to route HTMX Engine requests.
 */
final readonly class HtmxEngineDispatchHandler implements RequestHandlerInterface
{
    private HtmxEngineRelationsDispatcher $relationsDispatcher;
    private HtmxTicketEmailsDispatcher $ticketEmailsDispatcher;
    private HtmxRecordMergeDispatcher $recordMergeDispatcher;
    private HtmxRecordWorkspaceDispatcher $recordWorkspaceDispatcher;

    public function __construct(
        private HtmxEngineRequestHandler $parent,
        ?HtmxEngineRelationsDispatcher $relationsDispatcher = null,
        ?HtmxTicketEmailsDispatcher $ticketEmailsDispatcher = null,
        ?HtmxRecordMergeDispatcher $recordMergeDispatcher = null,
        ?HtmxRecordWorkspaceDispatcher $recordWorkspaceDispatcher = null,
    ) {
        $this->relationsDispatcher = $relationsDispatcher ?? new HtmxEngineRelationsDispatcher($this->parent);
        $this->ticketEmailsDispatcher = $ticketEmailsDispatcher ?? new HtmxTicketEmailsDispatcher(
            $this->parent,
            $this->parent->getEngineApi()->getCrudService()->getGuard()
        );
        $this->recordMergeDispatcher = $recordMergeDispatcher ?? new HtmxRecordMergeDispatcher($this->parent);
        $this->recordWorkspaceDispatcher = $recordWorkspaceDispatcher
            ?? new HtmxRecordWorkspaceDispatcher($this->parent);
    }

    /** Handles incoming request by resolving permission context and matching routes. */
    public function handle(ServerRequestInterface $r): ResponseInterface
    {
        $ctx = $this->parent->getContextFactory()->createFromRequest($r);
        if (strtoupper($r->getMethod()) === 'GET' && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $moduleName = $this->extractModuleName($this->parent->getPath());
        if ($moduleName !== null && !$this->isModuleAllowedForTier($r, $ctx, $moduleName)) {
            return $this->parent->getFactory()->createResponse(403);
        }

        try {
            $this->assertHtmxStateChangingMfa($r, $ctx, $moduleName);

            return $this->routeDataExchange($r, $ctx)
                ?? $this->routeFilterColumns($r, $ctx)
                ?? $this->routePicklists($r, $ctx)
                ?? $this->routeTags($r, $ctx)
                ?? $this->routeLanguageTranslations($r, $ctx)
                ?? $this->routeMediaUpload($r, $ctx)
                ?? $this->relationsDispatcher->route($r, $ctx)
                ?? $this->ticketEmailsDispatcher->route($r, $ctx)
                ?? $this->recordMergeDispatcher->route($r, $ctx)
                ?? $this->recordWorkspaceDispatcher->route($r, $ctx)
                ?? $this->routeEngineCrud($r, $ctx)
                ?? $this->parent->getFactory()->createResponse(404);
        } catch (MfaStepUpRequiredException $e) {
            return MfaStepUpResponseBuilder::buildFromException($this->parent->getFactory(), $e, $r);
        }
    }

    private function extractModuleName(string $path): ?string
    {
        if (
            $path === '/htmx/engine/media/upload'
            || preg_match('#^/htmx/engine/(?:system_tags|tags)/module/\d+#i', $path) === 1
        ) {
            return null;
        }

        if (preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)#', $path, $m)) {
            return self::normalizeModuleSlug($m[1]);
        }

        return null;
    }

    public static function normalizeModuleSlug(string $rawSlug): string
    {
        return str_replace('-', '_', strtolower(trim($rawSlug)));
    }

    private function assertHtmxStateChangingMfa(
        ServerRequestInterface $request,
        PermissionContext $ctx,
        ?string $moduleName,
    ): void {
        $method = strtoupper($request->getMethod());
        if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return;
        }
        $path = $request->getUri()->getPath();
        $targetModule = $moduleName;
        if ($targetModule === null && preg_match('#/htmx/engine/(?:system_tags|tags)/#i', $path) === 1) {
            $targetModule = 'system_tags';
        }
        if ($targetModule === null || $targetModule === '') {
            return;
        }
        $isDelete = $method === 'DELETE' || preg_match('#/(?:unlink|delete)$#i', $path) === 1;
        $isCreate = !$isDelete && $method === 'POST'
            && preg_match('#/htmx/engine/[a-zA-Z0-9_-]+(?:/(?:values|fields))?$#', $path) === 1;
        $operation = match (true) {
            $isDelete => 'delete',
            $isCreate => 'create',
            default   => 'edit',
        };

        $this->parent->getEngineApi()
            ->getCrudService()
            ->getGuard()
            ->assertOperationMfaStepUp($ctx, $targetModule, $operation);
    }

    private function isModuleAllowedForTier(
        ServerRequestInterface $request,
        PermissionContext $ctx,
        string $moduleName
    ): bool {
        $hasExplicitTierContext = $ctx->actorTierId !== AppTier::controlPlane()->tierId()
            || $this->resolveTierFromServerAttribute($request) !== null
            || $this->resolveTierFromScopeOrHost($request) !== null;
        if (!$hasExplicitTierContext) {
            return true;
        }
        $activeTier = $this->resolveActiveTier($request, $ctx->actorTierId);

        return $this->parent->getEngineApi()
            ->getModuleTierGuard()
            ->isModuleAllowedForTier($moduleName, $activeTier);
    }

    private function resolveActiveTier(ServerRequestInterface $request, int $actorTierId): AppTier
    {
        if ($actorTierId !== AppTier::controlPlane()->tierId()) {
            $actorTier = AppTier::tryFromTierId($actorTierId);
            if ($actorTier !== null) {
                return $actorTier;
            }
        }

        return $this->resolveTierFromServerAttribute($request)
            ?? $this->resolveTierFromScopeOrHost($request)
            ?? AppTier::tryFromPrefix($this->parent->getEngineApi()->getTablePrefix())
            ?? (new TierPrefixResolver())->resolveTier();
    }

    private function resolveTierFromServerAttribute(ServerRequestInterface $request): ?AppTier
    {
        $attr = $request->getAttribute('app_tier')
            ?? $request->getAttribute('tier')
            ?? $request->getAttribute('request_tier');
        if ($attr instanceof AppTier) {
            return $attr;
        }

        return is_string($attr) && $attr !== '' ? AppTier::tryFromProfile($attr) : null;
    }

    private function resolveTierFromScopeOrHost(ServerRequestInterface $request): ?AppTier
    {
        $scope = $request->getAttribute('app_scope');
        $fromScope = is_string($scope) && $scope !== ''
            ? AppTier::tryFromProfile($scope)
            : null;
        if ($fromScope !== null) {
            return $fromScope;
        }
        $host = ClientIpResolver::fromEnvironment()->resolveHost($request);

        return $host !== '' ? AppTier::tryFromHost($host) : null;
    }

    /** Routes data exchange operations (Data Import & Data Export modals and streaming). */
    private function routeDataExchange(ServerRequestInterface $r, PermissionContext $ctx): ?ResponseInterface
    {
        $path = $this->parent->getPath();
        $controller = $this->parent->getDataExchangeHtmxController();
        if ($controller === null) {
            return null;
        }

        return match (true) {
            (bool) preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)/export-modal$#', $path, $m)
                => $controller->actionExportModal($r, self::normalizeModuleSlug($m[1]), $ctx),
            (bool) preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)/export-download$#', $path, $m)
                => $controller->actionExportDownload($r, self::normalizeModuleSlug($m[1]), $ctx),
            (bool) preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)/import-modal$#', $path, $m)
                => $controller->actionImportModal(self::normalizeModuleSlug($m[1]), $ctx),
            (bool) preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)/import-upload$#', $path, $m)
                => $controller->actionUploadAndAnalyze($r, self::normalizeModuleSlug($m[1]), $ctx),
            (bool) preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)/import-start$#', $path, $m)
                => $controller->actionStartImport($r, self::normalizeModuleSlug($m[1]), $ctx),
            (bool) preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)/import-progress/(\d+)$#', $path, $m)
                => $controller->actionImportProgress(self::normalizeModuleSlug($m[1]), (int) $m[2], $ctx),
            default => null,
        };
    }

    /** Routes filter columns modal rendering, updating and resetting. */
    private function routeFilterColumns(ServerRequestInterface $r, PermissionContext $ctx): ?ResponseInterface
    {
        $path = $this->parent->getPath();
        $api = $this->parent->getFilterColumnsApi();
        if ($api === null) {
            return null;
        }
        $cardsApi = $api->getCardConfigController();

        return match (true) {
            (bool) preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)/filters/(\d+)/columns-modal$#', $path, $m)
                => $api->actionModal($r, self::normalizeModuleSlug($m[1]), (int) $m[2], $ctx),
            (bool) (preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)/filters/(\d+)/columns/reset$#', $path, $m)
                && $r->getMethod() === 'POST')
                => $api->actionReset($r, self::normalizeModuleSlug($m[1]), (int) $m[2], $ctx),
            (bool) (preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)/filters/(\d+)/columns$#', $path, $m)
                && $r->getMethod() === 'POST')
                => $api->actionSave($r, self::normalizeModuleSlug($m[1]), (int) $m[2], $ctx),
            (bool) preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)/filters/(\d+)/cards-modal$#', $path, $m)
                => $cardsApi->actionModal($r, self::normalizeModuleSlug($m[1]), (int) $m[2], $ctx),
            (bool) (preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)/filters/(\d+)/cards/reset$#', $path, $m)
                && $r->getMethod() === 'POST')
                => $cardsApi->actionReset($r, self::normalizeModuleSlug($m[1]), (int) $m[2], $ctx),
            (bool) (preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)/filters/(\d+)/cards$#', $path, $m)
                && $r->getMethod() === 'POST')
                => $cardsApi->actionSave($r, self::normalizeModuleSlug($m[1]), (int) $m[2], $ctx),
            default => null,
        };
    }

    /** Routes language translations listing, inline editing, adding and resetting. */
    private function routeLanguageTranslations(
        ServerRequestInterface $r,
        PermissionContext $ctx
    ): ?ResponseInterface {
        $path = $this->parent->getPath();
        $api = $this->parent->getLanguageTranslationsApi();
        if ($api === null) {
            return null;
        }
        $factory = $this->parent->getFactory();

        return match (true) {
            (bool) preg_match('#^/htmx/engine/system_languages/(\d+)/translations/(\d+)$#', $path, $m)
                => match ($r->getMethod()) {
                    'PUT'    => $api->update($r, (int) $m[1], (int) $m[2], $ctx),
                    'DELETE' => $api->delete((int) $m[1], (int) $m[2], $r, $ctx),
                    default  => $factory->createResponse(405),
                },
            (bool) preg_match('#^/htmx/engine/system_languages/(\d+)/translations$#', $path, $m)
                => match ($r->getMethod()) {
                    'GET'    => $api->list($r, (int) $m[1], $ctx),
                    'POST'   => $api->create($r, (int) $m[1], $ctx),
                    default  => $factory->createResponse(405),
                },
            default => null,
        };
    }

    /** Routes asynchronous media uploads. */
    private function routeMediaUpload(ServerRequestInterface $r, PermissionContext $ctx): ?ResponseInterface
    {
        $path = $this->parent->getPath();
        $mediaApi = $this->parent->getMediaUploadApi();

        if ($mediaApi !== null && $path === '/htmx/engine/media/upload' && $r->getMethod() === 'POST') {
            return $mediaApi->actionUpload($r->withAttribute('permission_context', $ctx));
        }

        return null;
    }

    /** Routes picklist value reordering, CRUD and item management. */
    private function routePicklists(ServerRequestInterface $r, PermissionContext $ctx): ?ResponseInterface
    {
        $path = $this->parent->getPath();
        $api = $this->parent->getPicklistValuesApi();
        $factory = $this->parent->getFactory();

        return match (true) {
            (bool) preg_match('#^/htmx/engine/system_picklists/(\d+)/values/reorder$#', $path, $m)
                => match ($r->getMethod()) {
                    'POST', 'PUT', 'PATCH' => $api->reorder($r, (int) $m[1], null, $ctx),
                    default                => $factory->createResponse(405),
                },
            (bool) preg_match('#^/htmx/engine/system_picklists/(\d+)/values/(\d+)$#', $path, $m)
                => match ($r->getMethod()) {
                    'PUT'    => $api->update($r, (int) $m[1], (int) $m[2], null, null, $ctx),
                    'DELETE' => $api->delete($r, (int) $m[1], (int) $m[2], null, null, $ctx),
                    default  => $factory->createResponse(405),
                },
            (bool) preg_match('#^/htmx/engine/system_picklists/(\d+)/values$#', $path, $m)
                => match ($r->getMethod()) {
                    'GET'   => $api->list((int) $m[1], null, $r, $ctx),
                    'POST'  => $api->create($r, (int) $m[1], $ctx),
                    default => $factory->createResponse(405),
                },
            default => null,
        };
    }

    /** Routes tag catalog CRUD, blocking, and inline user creation. */
    private function routeTags(ServerRequestInterface $r, PermissionContext $ctx): ?ResponseInterface
    {
        $path = $this->parent->getPath();
        if (!preg_match('#^/htmx/engine/(?:system_tags|tags)/#', $path)) {
            return null;
        }
        $api = $this->parent->getEngineApi()->getTagValuesApiController($this->parent->getContextFactory());
        if ($api === null) {
            return null;
        }
        $factory = $this->parent->getFactory();

        return match (true) {
            (bool) (preg_match('#^/htmx/engine/(?:system_tags|tags)/(\d+)/values/(\d+)/toggle-block$#', $path, $m)
                && $r->getMethod() === 'POST')
                => $api->toggleBlock($r, (int) $m[1], (int) $m[2], $ctx),
            (bool) preg_match('#^/htmx/engine/(?:system_tags|tags)/(\d+)/values/(\d+)$#', $path, $m)
                => match ($r->getMethod()) {
                    'PUT'    => $api->update($r, (int) $m[1], (int) $m[2], $ctx),
                    'DELETE' => $api->delete($r, (int) $m[1], (int) $m[2], $ctx),
                    default  => $factory->createResponse(405),
                },
            (bool) preg_match('#^/htmx/engine/(?:system_tags|tags)/(\d+)/values$#', $path, $m)
                => match ($r->getMethod()) {
                    'GET'   => $api->list((int) $m[1], $r, $ctx),
                    'POST'  => $api->create($r, (int) $m[1], $ctx),
                    default => $factory->createResponse(405),
                },
            (bool) (preg_match('#^/htmx/engine/(?:system_tags|tags)/module/(\d+)/inline$#', $path, $m)
                && $r->getMethod() === 'POST')
                => $api->createInline($r, (int) $m[1], $ctx),
            (bool) (preg_match('#^/htmx/engine/(?:system_tags|tags)/module/(\d+)$#', $path, $m)
                && $r->getMethod() === 'GET')
                => $api->listByModule((int) $m[1], $r, $ctx),
            default => null,
        };
    }

    /** Routes central engine CRUD endpoints. */
    private function routeEngineCrud(ServerRequestInterface $r, PermissionContext $ctx): ?ResponseInterface
    {
        $path = $this->parent->getPath();
        $engineApi = $this->parent->getEngineApi();
        $factory = $this->parent->getFactory();

        return match (true) {
            (bool) preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)/list$#', $path, $m)
                => $engineApi->actionList($r, self::normalizeModuleSlug($m[1]), $ctx),
            (bool) preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)/schema$#', $path, $m)
                => $engineApi->actionSchema(self::normalizeModuleSlug($m[1]), $ctx),
            (bool) preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)/(\d+)/timeline$#', $path, $m)
                => $engineApi->actionTimeline(self::normalizeModuleSlug($m[1]), (int) $m[2], $ctx, $r),
            (bool) preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)/(\d+)/status/(\d+)$#', $path, $m)
                => match ($r->getMethod()) {
                    'POST', 'PUT', 'PATCH' => $engineApi->actionStatus(
                        self::normalizeModuleSlug($m[1]), (int) $m[2], (int) $m[3], $ctx, $r
                    ),
                    default => $factory->createResponse(405),
                },
            (bool) preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)/(\d+)$#', $path, $m)
                => match ($r->getMethod()) {
                    'GET'         => $engineApi->actionRead(self::normalizeModuleSlug($m[1]), (int) $m[2], $ctx, $r),
                    'PUT', 'POST' => $engineApi->actionUpdate($r, self::normalizeModuleSlug($m[1]), (int) $m[2], $ctx),
                    'DELETE'      => $engineApi->actionDelete(self::normalizeModuleSlug($m[1]), (int) $m[2], $ctx, $r),
                    default       => $factory->createResponse(405),
                },
            (bool) preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)$#', $path, $m)
                => match ($r->getMethod()) {
                    'GET'    => $engineApi->actionList($r, self::normalizeModuleSlug($m[1]), $ctx),
                    'POST'   => $engineApi->actionCreate($r, self::normalizeModuleSlug($m[1]), $ctx),
                    default  => $factory->createResponse(405),
                },
            default => null,
        };
    }
}
