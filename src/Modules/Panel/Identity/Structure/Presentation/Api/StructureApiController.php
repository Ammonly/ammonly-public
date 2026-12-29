<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Instance\Domain\Model\UserInstance;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClient;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Structure\Application\Service\StructureManagementApplicationService;
use App\Modules\Panel\Identity\Structure\Application\Service\StructureReassignmentServiceInterface;
use App\Modules\Panel\Identity\Structure\Application\Service\StructureTreeBuilderInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Structure Management REST API Controller. */
final readonly class StructureApiController
{
    use ApiResponseTrait;

    private const string ERR_ACCESS_DENIED = 'Access denied.';
    private const string MSG_MAP_POINTS_FETCHED = 'Structure map points fetched';

    private StructureManagementApplicationService $structureService;

    /**
     * @param StructureManagementApplicationService|object $membershipRepo
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        object $membershipRepo,
        ?StructureTreeBuilderInterface $treeBuilder = null,
        ?StructureReassignmentServiceInterface $reassignmentService = null,
        ?object $structureRepo = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        $this->structureService = StructureManagementApplicationService::fromControllerArgs(
            $membershipRepo,
            $treeBuilder,
            $reassignmentService,
            $structureRepo
        );
    }

    private function resolveContext(?ServerRequestInterface $request, ?PermissionContext $ctx): ?PermissionContext
    {
        if ($ctx !== null) {
            return $ctx;
        }
        $attr = $request?->getAttribute(PermissionContext::class) ?? $request?->getAttribute('permission_context');

        return $attr instanceof PermissionContext ? $attr : null;
    }

    private function authorizeStructure(
        ?ServerRequestInterface $request,
        ?PermissionContext $ctx,
        ?string $requiredAction = null,
    ): ?ResponseInterface {
        $effective = $this->resolveContext($request, $ctx);
        if ($effective === null || !$effective->isAuthenticated()) {
            return $this->jsonStatusResponse($this->responseFactory, false, 'Authentication required.', null, 401);
        }

        $g = $this->permissionGuard;
        $allowed = $g !== null && ($requiredAction !== null
            ? ($g->canAction($effective, $requiredAction, 'system_structure')
                || $g->canAction($effective, $requiredAction, 'structure')
                || $g->canAction($effective, $requiredAction, 'system_structures')
                || $g->canTool($effective, 'structure'))
            : ($g->canView($effective, 'system_structure')
                || $g->canView($effective, 'structure')
                || $g->canView($effective, 'system_structures')
                || $g->canTool($effective, 'structure')));

        return $allowed
            ? null
            : $this->jsonStatusResponse($this->responseFactory, false, self::ERR_ACCESS_DENIED, null, 403);
    }

    private function authorizeNodeRecord(
        StructureManagementApplicationService $scopedService,
        ?ServerRequestInterface $request,
        ?PermissionContext $ctx,
        int $nodeId,
        string $operation,
    ): ?ResponseInterface {
        if (!$scopedService->hasStructureRepository()) {
            return null;
        }
        $subject = $scopedService->resolveAuthorizableNodeSubject($nodeId);
        if ($subject === null) {
            return $this->jsonStatusResponse($this->responseFactory, false, 'Structure unit not found.', null, 404);
        }
        $effective = $this->resolveContext($request, $ctx);
        $allowed = $effective !== null
            && $this->permissionGuard !== null
            && $this->permissionGuard->canRecord($effective, $subject, $operation);

        return $allowed
            ? null
            : $this->jsonStatusResponse($this->responseFactory, false, self::ERR_ACCESS_DENIED, null, 403);
    }

    private function resolveBoundTier(?ServerRequestInterface $request, ?PermissionContext $ctx): ?string
    {
        $localTier = (new TierPrefixResolver())->resolveTier();
        if (!$localTier->isControlPlane()) {
            return $localTier->value;
        }
        $effective = $this->resolveContext($request, $ctx);
        $actorTier = $effective !== null ? AppTier::tryFromTierId($effective->actorTierId) : null;
        $canCrossTier = $effective !== null
            && $this->permissionGuard !== null
            && $actorTier?->isControlPlane() === true
            && ($this->permissionGuard->canTool($effective, 'structure')
                || $this->permissionGuard->canTool($effective, 'server_instances'));
        $requested = $canCrossTier ? $this->extractRequestedTierCandidate($request) : null;

        return $requested ?? $actorTier?->value;
    }

    private function extractRequestedTierCandidate(?ServerRequestInterface $request): ?string
    {
        $rawTier = null;
        if ($request !== null) {
            $q = $request->getQueryParams();
            $body = RequestValidationService::extractBody($request);
            $rawTier = $q['tier'] ?? $q['level'] ?? $body['tier'] ?? $body['level'] ?? null;
        }
        $candidate = is_string($rawTier) && trim($rawTier) !== ''
            ? strtolower(trim($rawTier))
            : strtolower(trim((string) (SystemLevelResolver::resolveSessionLevel() ?? '')));

        return ($candidate !== '' && AppTier::tryFromProfile($candidate) !== null) ? $candidate : null;
    }

    private function resolveRemoteInstance(?ServerRequestInterface $req, ?PermissionContext $ctx = null): ?UserInstance
    {
        $effective = $this->resolveContext($req, $ctx);
        $actorTier = $effective !== null ? AppTier::tryFromTierId($effective->actorTierId) : null;
        if ($actorTier === null || !$actorTier->isControlPlane()) {
            return null;
        }
        $boundTier = $this->resolveBoundTier($req, $effective);

        return ($boundTier !== null && $boundTier !== '')
            ? SystemLevelResolver::resolveCrossTierInstance($boundTier)
            : null;
    }

    /** @param array<string, mixed> $query */
    private function proxyRemoteGet(
        UserInstance $inst, string $ep, array $query, string $msg, ?PermissionContext $ctx = null
    ): ResponseInterface {
        try {
            $res = (new RemoteInstanceApiClient(actorContext: $ctx))->get($inst, $ep, $query);

            return $this->jsonStatusResponse(
                $this->responseFactory, (bool) ($res['status'] ?? true),
                (string) ($res['message'] ?? $msg), $res['data'] ?? $res
            );
        } catch (Exception $e) {
            error_log('[StructureApiController] Remote GET failed: ' . $e->getMessage());

            return $this->jsonStatusResponse($this->responseFactory, false, 'Remote gateway unavailable.', [], 502);
        }
    }

    /** @param array<string, mixed> $payload */
    private function proxyRemotePost(
        UserInstance $inst, string $ep, array $payload, string $msg, ?PermissionContext $ctx = null
    ): ResponseInterface {
        try {
            $res = (new RemoteInstanceApiClient(actorContext: $ctx))->post($inst, $ep, $payload);

            return $this->jsonStatusResponse(
                $this->responseFactory, (bool) ($res['status'] ?? true),
                (string) ($res['message'] ?? $msg), $res['data'] ?? null
            );
        } catch (Exception $e) {
            error_log('[StructureApiController] Remote POST failed: ' . $e->getMessage());

            return $this->jsonStatusResponse($this->responseFactory, false, 'Remote operation failed.', null, 422);
        }
    }

    private function serviceForRequest(
        ?ServerRequestInterface $request, ?PermissionContext $ctx = null
    ): StructureManagementApplicationService {
        $boundTier = $this->resolveBoundTier($request, $ctx);
        if ($boundTier === null) {
            return $this->structureService;
        }
        $prefix = AppTier::tryFrom($boundTier)?->prefix() ?? (new TierPrefixResolver())->resolvePrefix();

        return $this->structureService->forPrefix($prefix);
    }

    public function tree(?ServerRequestInterface $request = null, ?PermissionContext $ctx = null): ResponseInterface
    {
        if (($denied = $this->authorizeStructure($request, $ctx)) !== null) {
            return $denied;
        }
        $remote = $this->resolveRemoteInstance($request, $ctx);
        if ($remote !== null) {
            $eff = $this->resolveContext($request, $ctx);

            return $this->proxyRemoteGet($remote, '/structure/tree', [], 'Structure tree fetched successfully', $eff);
        }
        $data = $this->serviceForRequest($request, $ctx)->buildTree();

        return $this->jsonStatusResponse($this->responseFactory, true, 'Structure tree fetched successfully', $data);
    }

    public function checkCanDelete(
        int $id, ?ServerRequestInterface $request = null, ?PermissionContext $ctx = null
    ): ResponseInterface {
        if (($denied = $this->authorizeStructure($request, $ctx, 'delete')) !== null) {
            return $denied;
        }
        $remote = $this->resolveRemoteInstance($request, $ctx);
        if ($remote !== null) {
            $ep = sprintf('/structure/%d/can-delete', $id);
            $eff = $this->resolveContext($request, $ctx);

            return $this->proxyRemoteGet($remote, $ep, [], 'Structure deletion check evaluated', $eff);
        }
        $scoped = $this->serviceForRequest($request, $ctx);
        $nodeDenied = $this->authorizeNodeRecord($scoped, $request, $ctx, $id, 'delete');

        return $nodeDenied ?? $this->jsonStatusResponse(
            $this->responseFactory, true, 'Structure deletion check evaluated', $scoped->canDeleteStructure($id)
        );
    }

    public function reassignAndDelete(
        ServerRequestInterface $request, int $id, ?PermissionContext $ctx = null
    ): ResponseInterface {
        if (($denied = $this->authorizeStructure($request, $ctx, 'delete')) !== null) {
            return $denied;
        }
        $body = RequestValidationService::extractBody($request);
        $targetId = (int) ($body['target_id'] ?? 0);
        if ($targetId <= 0 || $targetId === $id) {
            $errMsg = 'Valid target structure ID is required for reassignment.';

            return $this->jsonStatusResponse($this->responseFactory, false, $errMsg, null, 400);
        }
        $remote = $this->resolveRemoteInstance($request, $ctx);
        $okMsg = 'Structure reallocated and deleted successfully.';
        $ep = sprintf('/structure/%d/reassign', $id);
        $eff = $this->resolveContext($request, $ctx);

        return $remote !== null
            ? $this->proxyRemotePost($remote, $ep, ['target_id' => $targetId], $okMsg, $eff)
            : $this->executeLocalReassignAndDelete($request, $ctx, $id, $targetId, $okMsg);
    }

    private function executeLocalReassignAndDelete(
        ServerRequestInterface $request, ?PermissionContext $ctx, int $id, int $targetId, string $okMsg
    ): ResponseInterface {
        $scoped = $this->serviceForRequest($request, $ctx);
        $denied = $this->authorizeNodeRecord($scoped, $request, $ctx, $id, 'delete')
            ?? $this->authorizeNodeRecord($scoped, $request, $ctx, $targetId, 'edit');
        if ($denied !== null) {
            return $denied;
        }
        try {
            $scoped->reassignAndRemoveStructure($id, $targetId);

            return $this->jsonStatusResponse($this->responseFactory, true, $okMsg);
        } catch (Exception $e) {
            error_log('[StructureApiController] reassignAndDelete failed: ' . $e->getMessage());
            $errMsg = 'Unable to reassign and delete structure unit.';

            return $this->jsonStatusResponse($this->responseFactory, false, $errMsg, null, 422);
        }
    }

    public function users(
        int $id, ?ServerRequestInterface $request = null, ?PermissionContext $ctx = null
    ): ResponseInterface {
        if (($denied = $this->authorizeStructure($request, $ctx)) !== null) {
            return $denied;
        }
        $remote = $this->resolveRemoteInstance($request, $ctx);
        if ($remote !== null) {
            $ep = sprintf('/structure/%d/users', $id);
            $eff = $this->resolveContext($request, $ctx);

            return $this->proxyRemoteGet($remote, $ep, [], 'Assigned users fetched successfully', $eff);
        }
        $scoped = $this->serviceForRequest($request, $ctx);
        $nodeDenied = $this->authorizeNodeRecord($scoped, $request, $ctx, $id, 'read');

        return $nodeDenied ?? $this->jsonStatusResponse(
            $this->responseFactory, true, 'Assigned users fetched successfully', $scoped->getStructureUsers($id)
        );
    }

    public function syncUsers(
        ServerRequestInterface $request, int $id, ?PermissionContext $ctx = null
    ): ResponseInterface {
        if (($denied = $this->authorizeStructure($request, $ctx, 'edit')) !== null) {
            return $denied;
        }
        $body = RequestValidationService::extractBody($request);
        $rawUserIds = $body['user_ids'] ?? [];
        $userIds = is_array($rawUserIds) ? array_values(array_filter(array_map('intval', $rawUserIds))) : [];
        $remote = $this->resolveRemoteInstance($request, $ctx);
        if ($remote !== null) {
            $ep = sprintf('/structure/%d/users', $id);
            $eff = $this->resolveContext($request, $ctx);

            return $this->proxyRemotePost($remote, $ep, ['user_ids' => $userIds], 'Assigned users synchronized', $eff);
        }

        return $this->executeLocalSyncUsers($request, $ctx, $id, $userIds);
    }

    /** @param list<int> $userIds */
    private function executeLocalSyncUsers(
        ServerRequestInterface $request, ?PermissionContext $ctx, int $id, array $userIds
    ): ResponseInterface {
        $scoped = $this->serviceForRequest($request, $ctx);
        $nodeDenied = $this->authorizeNodeRecord($scoped, $request, $ctx, $id, 'edit');
        if ($nodeDenied !== null) {
            return $nodeDenied;
        }
        if ($userIds === [] && ($scoped->canDeleteStructure($id)['record_count'] ?? 0) > 0) {
            $msg = 'Cannot remove all users from a structure node that owns active records.';

            return $this->jsonStatusResponse($this->responseFactory, false, $msg, null, 409);
        }
        $scoped->syncStructureUsers($id, $userIds);

        return $this->jsonStatusResponse($this->responseFactory, true, 'Assigned users synchronized successfully');
    }

    public function mapPoints(
        int $currentId = 0, ?ServerRequestInterface $request = null, ?PermissionContext $ctx = null
    ): ResponseInterface {
        if (($denied = $this->authorizeStructure($request, $ctx)) !== null) {
            return $denied;
        }
        $remote = $this->resolveRemoteInstance($request, $ctx);
        if ($remote !== null) {
            $query = ['current_id' => $currentId];
            $eff = $this->resolveContext($request, $ctx);

            return $this->proxyRemoteGet($remote, '/structure/map-points', $query, self::MSG_MAP_POINTS_FETCHED, $eff);
        }
        $points = $this->serviceForRequest($request, $ctx)->collectMapPoints($currentId);

        return $this->jsonStatusResponse($this->responseFactory, true, self::MSG_MAP_POINTS_FETCHED, $points);
    }
}
