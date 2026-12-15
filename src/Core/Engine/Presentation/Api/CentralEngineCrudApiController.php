<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\ApiFieldProjectionGuard;
use App\Core\Api\Domain\Model\ActorCompiledManifest;
use App\Core\Engine\Application\Security\{CrossTierBoundaryGuard, TimelineEventFieldFilter};
use App\Core\Engine\Application\Service\{
    Contract\EngineCrudApiInterface, RelationMmManager, SystemLevelResolver, UniversalCrudService,
};
use App\Core\Engine\Domain\{Exception\PermissionDeniedException, Model\FieldMetadata, Model\PermissionContext};
use App\Core\Engine\Presentation\Api\Support\RemoteCrudAccessGuard;
use App\Core\Grid\GridRequest;
use App\Core\Instance\Application\Service\{InstanceContextManagerInterface, RemoteInstanceEngineGatewayInterface};
use App\Core\Instance\Domain\Model\UserInstance;
use App\Shared\Infrastructure\{Http\ApiResponseTrait, Validation\RequestValidationService};
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};

/** Handles core CRUD REST endpoints for CentralEngineApiController. */
final readonly class CentralEngineCrudApiController implements EngineCrudApiInterface
{
    use ApiResponseTrait;

    private const string HEADER_CACHE_CONTROL = 'Cache-Control';
    private const string CACHE_PRIVATE_NO_STORE = 'private, no-store';

    public function __construct(
        private UniversalCrudService $crudService, private Psr17Factory $psr17,
        private ?InstanceContextManagerInterface $instanceContextManager = null,
        private ?RemoteInstanceEngineGatewayInterface $remoteGateway = null,
        private ?RelationMmManager $relationMmManager = null,
    ) {}

    public function actionList(
        ServerRequestInterface $request, string $module, PermissionContext $context
    ): ResponseInterface {
        self::releaseSessionLock();
        try {
            $gridRequest = GridRequest::fromRequest($request);
            $safeLevel = $this->guardModuleAndLevel($module, $gridRequest->level, $context);
            $gridRequest = $gridRequest->withLevel($safeLevel);
            $params = $request->getQueryParams();
            $filterId = isset($params['filter_id']) ? (int) $params['filter_id'] : null;
            if (($activeInstance = $this->resolveRemoteInstance($safeLevel, $request)) !== null) {
                $this->authorizeRemote($module, $context, 'read');
                $remoteRes = $this->resolveGateway($context)
                    ->fetchList($activeInstance, $module, $gridRequest, $filterId);
                $data = $remoteRes['data'] ?? $remoteRes;
                $filtered = is_array($data)
                    ? RemoteCrudAccessGuard::filterRemoteReadData($this->crudService, $module, $context, $data) : [];
                return $this->jsonSuccess($this->psr17, $filtered);
            }
            $result = $this->crudService->list($module, $gridRequest, $context, $filterId);
            $manifestAttr = $request->getAttribute('actor_compiled_manifest');
            $rows = (new ApiFieldProjectionGuard())->projectRecordList(
                $module, $result->rows, $manifestAttr instanceof ActorCompiledManifest ? $manifestAttr : null
            );
            if (!empty($params['fields']) && is_string($params['fields'])) {
                $requestedFields = array_flip(array_map('trim', explode(',', $params['fields'])));
                $rows = array_map(static fn(array $r): array => array_intersect_key($r, $requestedFields), $rows);
            }

            return $this->jsonSuccess($this->psr17, [
                'records' => $rows, 'total' => $result->totalRecords, 'page' => $result->gridRequest->page,
                'limit' => $result->gridRequest->limit, 'total_pages' => $result->totalPages,
                'sort_by' => $result->gridRequest->sortColumn, 'sort_order' => $result->gridRequest->sortDirection,
                'status_counts' => $result->statusCounts, 'available_letters' => $result->availableLetters,
                'facets' => $result->facetsIncluded,
            ]);
        } catch (\Exception $e) {
            return $this->handleApiException($this->psr17, $e);
        }
    }

    public function actionSchema(
        string $module, PermissionContext $context, ?ServerRequestInterface $request = null
    ): ResponseInterface {
        self::releaseSessionLock();
        try {
            $safeLevel = $this->guardModuleAndLevel($module, $this->extractRequestLevel($request), $context);
            return $this->tryRemoteSchema($module, $context, $safeLevel, $request)
                ?? $this->resolveLocalSchemaResponse($module, $context, $request);
        } catch (\Exception $e) {
            return $this->handleApiException($this->psr17, $e);
        }
    }

    private static function releaseSessionLock(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
    }

    private function tryRemoteSchema(
        string $m, PermissionContext $ctx, ?string $lvl = null, ?ServerRequestInterface $req = null
    ): ?ResponseInterface {
        if (($inst = $this->resolveRemoteInstance($lvl, $req)) === null) { return null; }
        $this->authorizeRemote($m, $ctx, 'read');
        $remoteRes = $this->resolveGateway($ctx)->fetchSchema($inst, $m);
        $data = $remoteRes['data'] ?? $remoteRes;
        return $this->jsonSuccess($this->psr17, is_array($data) ? $data : []);
    }

    private function resolveLocalSchemaResponse(
        string $module, PermissionContext $context, ?ServerRequestInterface $request
    ): ResponseInterface {
        $schema = $this->crudService->schema($module, $context);
        $etag = '"' . hash('sha256', (string) json_encode($schema)) . '"';
        $ifNoneMatch = $request !== null ? $request->getHeaderLine('If-None-Match') : '';
        $res = ($ifNoneMatch !== '' && (trim($ifNoneMatch, '"') === trim($etag, '"') || $ifNoneMatch === '*'))
            ? $this->psr17->createResponse(304)
            : $this->jsonSuccess($this->psr17, ['schema' => $schema]);

        return $res->withHeader('ETag', $etag)->withHeader(self::HEADER_CACHE_CONTROL, self::CACHE_PRIVATE_NO_STORE);
    }

    public function actionRead(
        string $module, int $id, PermissionContext $context, ?ServerRequestInterface $request = null
    ): ResponseInterface {
        self::releaseSessionLock();
        try {
            $level = $this->guardModuleAndLevel($module, $this->extractRequestLevel($request), $context);
            if (($inst = $this->resolveRemoteInstance($level, $request)) !== null) {
                $this->authorizeRemote($module, $context, 'read');
                $remoteRes = $this->resolveGateway($context)->fetchRecord($inst, $module, $id);
                $data = $remoteRes['data'] ?? $remoteRes;
                $norm = is_array($data) ? $data : ['record' => $data];
                return $this->jsonSuccess(
                    $this->psr17,
                    RemoteCrudAccessGuard::filterRemoteReadData($this->crudService, $module, $context, $norm)
                );
            }
            $manifest = $request?->getAttribute('actor_compiled_manifest');
            $record = (new ApiFieldProjectionGuard())->projectRecord(
                $module, $this->crudService->read($module, $id, $context, $level),
                $manifest instanceof ActorCompiledManifest ? $manifest : null
            );
            return $this->jsonSuccess($this->psr17, ['record' => $record]);
        } catch (\Exception $e) {
            return $this->handleApiException($this->psr17, $e);
        }
    }

    public function actionNavigation(
        ServerRequestInterface $request, string $module, int $id, PermissionContext $context
    ): ResponseInterface {
        self::releaseSessionLock();
        try {
            $gridRequest = GridRequest::fromRequest($request);
            $safeLevel = $this->guardModuleAndLevel($module, $gridRequest->level, $context);
            $gridRequest = $gridRequest->withLevel($safeLevel);
            $params = $request->getQueryParams();
            $filterId = isset($params['filter_id']) ? (int) $params['filter_id'] : null;
            if (($inst = $this->resolveRemoteInstance($safeLevel, $request)) !== null) {
                $this->authorizeRemote($module, $context, 'read');
                $remoteRes = $this->resolveGateway($context)
                    ->fetchNavigation($inst, $module, $id, $gridRequest, $filterId);
                $data = $remoteRes['data'] ?? $remoteRes;
                return $this->jsonSuccess($this->psr17, is_array($data) ? $data : []);
            }
            return $this->jsonSuccess(
                $this->psr17,
                $this->crudService->getNavigation($module, $id, $gridRequest, $context, $filterId)->toArray()
            );
        } catch (\Exception $e) {
            return $this->handleApiException($this->psr17, $e);
        }
    }

    public function actionCreate(
        ServerRequestInterface $request, string $module, PermissionContext $context
    ): ResponseInterface {
        try {
            $input = $this->prepareWriteInput($request, $module, $context);
            $rawLevel = isset($input['_level']) && is_string($input['_level'])
                ? $input['_level'] : $this->extractRequestLevel($request);
            $level = $this->guardModuleAndLevel($module, $rawLevel, $context);
            $activeInstance = $this->resolveRemoteInstance($level, $request);
            if (!RemoteCrudAccessGuard::isEngineCreateAllowed(
                $this->crudService, $module, $level, $context, $activeInstance !== null
            )) {
                return $this->jsonError(
                    $this->psr17, sprintf('Direct Engine record creation is disabled for module "%s".', $module), 405
                )->withHeader('Allow', 'GET, PUT, PATCH, DELETE');
            }
            if ($activeInstance !== null) {
                $this->authorizeRemote($module, $context, 'create');
                unset($input['_level']);
                $input = RemoteCrudAccessGuard::filterRemoteWriteInput($this->crudService, $module, $context, $input);
                $remoteRes = $this->resolveGateway($context)->createRecord($activeInstance, $module, $input);
                $data = $remoteRes['data'] ?? $remoteRes;
                $payload = is_array($data) ? $data : ['id' => $data];
            } else {
                if ($level !== null) { $input['_level'] = $level; }
                $linkTarget = $this->resolveAndAuthorizeSourceLink($request, $input, $context);
                $newId = $this->crudService->create($module, $input, $context);
                if ($linkTarget !== null && $this->relationMmManager !== null) {
                    $this->relationMmManager->linkRecords($linkTarget[0], $linkTarget[1], $module, $newId);
                }
                $payload = ['id' => $newId];
            }

            return $this->jsonSuccess($this->psr17, $payload, 201);
        } catch (\Exception $e) {
            return $this->handleApiException($this->psr17, $e, $request);
        }
    }

    /** @param array<string, mixed> $input @return array{0: string, 1: int}|null */
    private function resolveAndAuthorizeSourceLink(
        ServerRequestInterface $request, array $input, PermissionContext $context
    ): ?array {
        $queryParams = $request->getQueryParams();
        $sourceModule = trim((string) ($input['source_module'] ?? $queryParams['source_module'] ?? ''));
        $sourceId = (int) ($input['source_id'] ?? $queryParams['source_id'] ?? 0);
        if ($this->relationMmManager === null || $sourceModule === '' || $sourceId <= 0) {
            return null;
        }
        CrossTierBoundaryGuard::assertModuleTierBoundary($sourceModule, $context);
        if (!$this->crudService->canAccessRecord($sourceModule, $sourceId, $context, 'update')) {
            throw new PermissionDeniedException(sprintf(
                'Insufficient permission to link record #%d in module "%s".', $sourceId, $sourceModule
            ));
        }

        return [$sourceModule, $sourceId];
    }

    public function actionUpdate(
        ServerRequestInterface $request, string $module, int $id, PermissionContext $context
    ): ResponseInterface {
        try {
            $input = $this->prepareWriteInput($request, $module, $context);
            $rawLevel = isset($input['_level']) && is_string($input['_level'])
                ? $input['_level'] : $this->extractRequestLevel($request);
            $level = $this->guardModuleAndLevel($module, $rawLevel, $context);
            $activeInstance = $this->resolveRemoteInstance($level, $request);
            if ($activeInstance !== null) {
                $this->authorizeRemote($module, $context, 'update');
                unset($input['_level']);
                $input = RemoteCrudAccessGuard::filterRemoteWriteInput($this->crudService, $module, $context, $input);
                $remoteRes = $this->resolveGateway($context)->updateRecord($activeInstance, $module, $id, $input);
                $data = $remoteRes['data'] ?? $remoteRes;
                return $this->jsonSuccess($this->psr17, is_array($data) ? $data : ['id' => $id, 'updated' => true]);
            }
            if ($level !== null) { $input['_level'] = $level; }
            $this->crudService->update($module, $id, $input, $context);

            return $this->jsonSuccess($this->psr17, ['id' => $id, 'updated' => true]);
        } catch (\Exception $e) {
            return $this->handleApiException($this->psr17, $e, $request);
        }
    }

    public function actionDelete(
        string $module, int $id, PermissionContext $context, ?ServerRequestInterface $request = null
    ): ResponseInterface {
        try {
            $level = $this->guardModuleAndLevel($module, $this->extractRequestLevel($request), $context);
            if (($inst = $this->resolveRemoteInstance($level, $request)) !== null) {
                $this->authorizeRemote($module, $context, 'delete');
                $this->resolveGateway($context)->deleteRecord($inst, $module, $id);
            } else {
                $this->crudService->delete($module, $id, $context, $level);
            }
            return $this->jsonSuccess($this->psr17, []);
        } catch (\Exception $e) {
            return $this->handleApiException($this->psr17, $e, $request);
        }
    }

    public function actionStatus(
        string $module, int $id, int $status, PermissionContext $context, ?ServerRequestInterface $request = null
    ): ResponseInterface {
        try {
            $level = $this->guardModuleAndLevel($module, $this->extractRequestLevel($request), $context);
            if (($inst = $this->resolveRemoteInstance($level, $request)) !== null) {
                $this->authorizeRemote($module, $context, 'update');
                $this->resolveGateway($context)->updateStatus($inst, $module, $id, $status);
            } else {
                $this->crudService->updateRecordStatus($module, $id, $status, $context, $level);
            }
            return $this->jsonSuccess($this->psr17, ['id' => $id, 'record_status' => $status]);
        } catch (\Exception $e) {
            return $this->handleApiException($this->psr17, $e, $request);
        }
    }

    public function actionTimeline(
        string $module, int $id, PermissionContext $context, ?ServerRequestInterface $request = null
    ): ResponseInterface {
        self::releaseSessionLock();
        try {
            $level = $this->guardModuleAndLevel($module, $this->extractRequestLevel($request), $context);
            if (($inst = $this->resolveRemoteInstance($level, $request)) !== null) {
                $this->authorizeRemote($module, $context, 'read');
                $remoteRes = $this->resolveGateway($context)->fetchTimeline($inst, $module, $id);
                $data = $remoteRes['data'] ?? $remoteRes;
                return $this->jsonSuccess($this->psr17, is_array($data) ? $data : []);
            }
            $params = $request !== null ? $request->getQueryParams() : [];
            $page = max(1, (int) ($params['page'] ?? 1));
            $limit = max(1, min(100, (int) ($params['limit'] ?? 20)));
            $pagedResult = $this->crudService->getTimelinePage($module, $id, $context, $page, $limit, $level);
            $pagedEvents = $pagedResult['events'];
            $totalCount = $pagedResult['total_count'];
            $meta = $this->crudService->getMetadataRepository();
            $lookupModule = SystemLevelResolver::resolveModuleLookupName($module, $level, $meta);
            $fieldLabels = (new TimelineEventFieldFilter($this->crudService->getGuard()))->filterFieldLabels(
                $module,
                Support\TimelineFieldLabelResolver::resolve($meta, $lookupModule, $request),
                $context
            );
            return $this->jsonSuccess($this->psr17, [
                'module' => $module, 'record_id' => $id, 'count' => count($pagedEvents),
                'total_count' => $totalCount, 'page' => $page, 'limit' => $limit,
                'has_more' => (($page - 1) * $limit + $limit) < $totalCount,
                'events' => $pagedEvents, 'field_labels' => $fieldLabels,
            ]);
        } catch (\Exception $e) {
            return $this->handleApiException($this->psr17, $e);
        }
    }

    public function actionFields(
        string $moduleNameOrId, PermissionContext $context, ?ServerRequestInterface $request = null
    ): ResponseInterface {
        self::releaseSessionLock();
        try {
            $level = $request !== null ? GridRequest::fromRequest($request)->level : null;
            $safeLevel = $this->guardModuleAndLevel($moduleNameOrId, $level, $context);
            if (($inst = $this->resolveRemoteInstance($safeLevel, $request)) !== null) {
                $this->authorizeRemote($moduleNameOrId, $context, 'read');
                $remoteRes = $this->resolveGateway($context)->fetchFields($inst, $moduleNameOrId);
                $data = $remoteRes['data'] ?? $remoteRes['fields'] ?? $remoteRes;
                return $this->jsonSuccess($this->psr17, is_array($data) ? $data : [])
                    ->withHeader(self::HEADER_CACHE_CONTROL, self::CACHE_PRIVATE_NO_STORE);
            }
            $meta = $this->crudService->getMetadataRepository();
            $module = ctype_digit($moduleNameOrId)
                ? $meta->findModuleById((int) $moduleNameOrId) : $meta->findModule($moduleNameOrId);
            $guard = $this->crudService->getGuard();
            $guard->assertReadAccess($module, $context);
            $readable = array_values(array_filter(
                $meta->findFields($module->id),
                static fn(FieldMetadata $f): bool => $guard->canField($context, $module->name, $f->fieldKey, 'read')
            ));
            return $this->jsonSuccess(
                $this->psr17, array_map(static fn(FieldMetadata $f): array => $f->toArray(), $readable)
            )->withHeader(self::HEADER_CACHE_CONTROL, self::CACHE_PRIVATE_NO_STORE);
        } catch (\Exception $e) {
            return $this->handleApiException($this->psr17, $e);
        }
    }

    private function guardModuleAndLevel(string $m, ?string $lvl, PermissionContext $ctx): ?string
    { return RemoteCrudAccessGuard::guardModuleAndLevel($this->crudService, $m, $lvl, $ctx); }
    private function authorizeRemote(string $m, PermissionContext $ctx, string $op): void
    {
        RemoteCrudAccessGuard::authorizeOperation($this->crudService, $m, $ctx, $op);
        if ($op !== 'read') { $this->crudService->getGuard()->assertOperationMfaStepUp($ctx, $m, $op); }
    }
    private function resolveRemoteInstance(?string $l = null, ?ServerRequestInterface $r = null): ?UserInstance
    {
        return $r?->getAttribute('internal_subrequest') === true
            ? null
            : RemoteCrudAccessGuard::resolveRemoteInstance($this->instanceContextManager, $this->remoteGateway, $l);
    }
    private function resolveGateway(?PermissionContext $ctx = null): RemoteInstanceEngineGatewayInterface
    { return RemoteCrudAccessGuard::resolveGateway($this->remoteGateway, $ctx); }

    /** @return array<string, mixed> */
    private function prepareWriteInput(ServerRequestInterface $req, string $module, PermissionContext $ctx): array
    {
        $input = (new RequestValidationService())->extractSanitizedBody($req);
        if (($reqLevel = $this->extractRequestLevel($req)) !== null && !isset($input['_level'])) {
            $input['_level'] = $reqLevel;
        }
        $manifest = $req->getAttribute('actor_compiled_manifest');
        $g = $this->crudService->getGuard();
        $canState = $g->canAction($ctx, 'edit_state', $module) || $g->canAction($ctx, 'modify_special_access', $module);
        return (new ApiFieldProjectionGuard())->guardAndSanitizeEngineWrite(
            $module, $input, $manifest instanceof ActorCompiledManifest ? $manifest : null,
            $canState, $req->getAttribute('auth_type') === 'token'
        );
    }

    private function extractRequestLevel(?ServerRequestInterface $req): ?string
    { return GridRequest::extractLevelFromRequest($req); }
}
