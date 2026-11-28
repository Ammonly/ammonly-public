<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Structure\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Instance\Domain\Model\UserInstance;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClient;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Structure\Application\Service\StructureReassignmentServiceInterface;
use App\Modules\Structure\Application\Service\StructureTreeBuilder;
use App\Modules\Structure\Application\Service\StructureTreeBuilderInterface;
use App\Modules\Structure\Domain\Model\StructureNode;
use App\Modules\Structure\Domain\Repository\StructureMembershipRepositoryInterface;
use App\Modules\Structure\Domain\Repository\StructureRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Structure Management REST API Controller.
 */
final readonly class StructureApiController
{
    use ApiResponseTrait;

    private const array ALLOWED_TIERS = ['panel', 'helpdesk', 'crm', 'shop'];
    private const string ERR_ACCESS_DENIED = 'Access denied.';
    private const string MSG_MAP_POINTS_FETCHED = 'Structure map points fetched';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private StructureMembershipRepositoryInterface $membershipRepo,
        private StructureTreeBuilderInterface $treeBuilder,
        private StructureReassignmentServiceInterface $reassignmentService,
        private ?StructureRepositoryInterface $structureRepo = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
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
        ?string $requiredAction = null
    ): ?ResponseInterface {
        $effective = $this->resolveContext($request, $ctx);
        if ($effective === null || !$effective->isAuthenticated()) {
            return $this->jsonStatusResponse($this->responseFactory, false, 'Authentication required.', null, 401);
        }

        $guard = $this->permissionGuard;
        $allowed = false;
        if ($guard !== null) {
            $allowed = $requiredAction !== null
                ? ($guard->canAction($effective, $requiredAction, 'system_structure')
                    || $guard->canAction($effective, $requiredAction, 'structure')
                    || $guard->canAction($effective, $requiredAction, 'system_structures')
                    || $guard->canTool($effective, 'structure'))
                : ($guard->canView($effective, 'system_structure')
                    || $guard->canView($effective, 'structure')
                    || $guard->canView($effective, 'system_structures')
                    || $guard->canTool($effective, 'structure'));
        }

        return $allowed
            ? null
            : $this->jsonStatusResponse($this->responseFactory, false, self::ERR_ACCESS_DENIED, null, 403);
    }

    private function authorizeNodeRecord(
        self $scoped,
        ?ServerRequestInterface $request,
        ?PermissionContext $ctx,
        int $nodeId,
        string $operation
    ): ?ResponseInterface {
        if ($scoped->structureRepo === null) {
            return null;
        }
        $node = $scoped->structureRepo->findById($nodeId);
        if ($node === null || $node->getSpecialAccess() !== 1) {
            return $this->jsonStatusResponse($this->responseFactory, false, 'Structure unit not found.', null, 404);
        }
        $effective = $this->resolveContext($request, $ctx);
        $subject = [
            'id'             => $nodeId,
            'module'         => 'structure',
            'module_name'    => 'structure',
            'owner'          => $node->getOwner(),
            'co_owners'      => $node->getCoOwners(),
            'special_access' => $node->getSpecialAccess(),
        ];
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
        if (!$localTier->isPanel()) {
            return $localTier->value;
        }
        $effective = $this->resolveContext($request, $ctx);
        $actorTier = $effective !== null ? AppTier::tryFromTierId($effective->actorTierId) : null;
        $canCrossTier = $effective !== null
            && $this->permissionGuard !== null
            && $actorTier?->isPanel() === true
            && (
                $this->permissionGuard->canTool($effective, 'structure')
                || $this->permissionGuard->canTool($effective, 'server_instances')
            );
        $requested = $canCrossTier ? $this->extractRequestedTierCandidate($request) : null;

        return $requested ?? $actorTier?->value;
    }

    private function extractRequestedTierCandidate(?ServerRequestInterface $request): ?string
    {
        $rawTier = null;
        if ($request !== null) {
            $q = $request->getQueryParams();
            $body = is_array($request->getParsedBody()) ? $request->getParsedBody() : [];
            $rawTier = $q['tier'] ?? $q['level'] ?? $body['tier'] ?? $body['level'] ?? null;
        }
        $candidate = is_string($rawTier) && trim($rawTier) !== ''
            ? strtolower(trim($rawTier))
            : strtolower(trim((string) (SystemLevelResolver::resolveSessionLevel() ?? '')));

        return in_array($candidate, self::ALLOWED_TIERS, true) ? $candidate : null;
    }

    private function resolveRemoteInstance(?ServerRequestInterface $req, ?PermissionContext $ctx = null): ?UserInstance
    {
        $effective = $this->resolveContext($req, $ctx);
        $actorTier = $effective !== null ? AppTier::tryFromTierId($effective->actorTierId) : null;
        if ($actorTier === null || !$actorTier->isPanel()) {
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
                $this->responseFactory,
                (bool) ($res['status'] ?? true),
                (string) ($res['message'] ?? $msg),
                $res['data'] ?? $res
            );
        } catch (Exception $e) {
            error_log('[StructureApiController] Remote GET failed: ' . $e->getMessage());
            return $this->jsonStatusResponse($this->responseFactory, false, 'Remote gateway unavailable.', [], 502);
        }
    }

    /** @param array<string, mixed> $payload */
    private function proxyRemotePost(UserInstance $inst, string $ep, array $payload, string $msg): ResponseInterface
    {
        try {
            $res = (new RemoteInstanceApiClient())->post($inst, $ep, $payload);
            return $this->jsonStatusResponse(
                $this->responseFactory,
                (bool) ($res['status'] ?? true),
                (string) ($res['message'] ?? $msg),
                $res['data'] ?? null
            );
        } catch (Exception $e) {
            error_log('[StructureApiController] Remote POST failed: ' . $e->getMessage());
            return $this->jsonStatusResponse($this->responseFactory, false, 'Remote operation failed.', null, 422);
        }
    }

    private function forRequest(?ServerRequestInterface $request, ?PermissionContext $ctx = null): self
    {
        $boundTier = $this->resolveBoundTier($request, $ctx);
        if ($boundTier === null) {
            return $this;
        }
        $prefix = AppTier::tryFrom($boundTier)?->prefix() ?? (new TierPrefixResolver())->resolvePrefix();
        $mem = method_exists($this->membershipRepo, 'forPrefix')
            ? $this->membershipRepo->forPrefix($prefix)
            : $this->membershipRepo;
        $str = ($this->structureRepo !== null && method_exists($this->structureRepo, 'forPrefix'))
            ? $this->structureRepo->forPrefix($prefix)
            : $this->structureRepo;
        $tree = $str !== null ? new StructureTreeBuilder($str) : $this->treeBuilder;
        $reassign = method_exists($this->reassignmentService, 'forPrefix')
            ? $this->reassignmentService->forPrefix($prefix)
            : $this->reassignmentService;

        return new self($this->responseFactory, $mem, $tree, $reassign, $str, $this->permissionGuard);
    }

    public function tree(?ServerRequestInterface $request = null, ?PermissionContext $ctx = null): ResponseInterface
    {
        if (($denied = $this->authorizeStructure($request, $ctx)) !== null) {
            return $denied;
        }
        $remote = $this->resolveRemoteInstance($request, $ctx);
        if ($remote !== null) {
            return $this->proxyRemoteGet($remote, '/structure/tree', [], 'Structure tree fetched successfully');
        }
        $data = $this->forRequest($request, $ctx)->treeBuilder->buildTree();

        return $this->jsonStatusResponse($this->responseFactory, true, 'Structure tree fetched successfully', $data);
    }

    public function checkCanDelete(
        int $id,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $ctx = null
    ): ResponseInterface {
        if (($denied = $this->authorizeStructure($request, $ctx, 'delete')) !== null) {
            return $denied;
        }
        $remote = $this->resolveRemoteInstance($request, $ctx);
        if ($remote !== null) {
            $ep = sprintf('/structure/%d/can-delete', $id);
            return $this->proxyRemoteGet($remote, $ep, [], 'Structure deletion check evaluated');
        }
        $scoped = $this->forRequest($request, $ctx);
        $nodeDenied = $this->authorizeNodeRecord($scoped, $request, $ctx, $id, 'delete');

        return $nodeDenied ?? $this->jsonStatusResponse(
            $this->responseFactory, true, 'Structure deletion check evaluated',
            $scoped->reassignmentService->canDeleteStructure($id)
        );
    }

    public function reassignAndDelete(
        ServerRequestInterface $request, int $id, ?PermissionContext $ctx = null
    ): ResponseInterface {
        if (($denied = $this->authorizeStructure($request, $ctx, 'delete')) !== null) {
            return $denied;
        }

        $body = is_array($request->getParsedBody()) ? $request->getParsedBody() : [];
        $targetId = (int) ($body['target_id'] ?? 0);
        if ($targetId <= 0 || $targetId === $id) {
            $errMsg = 'Valid target structure ID is required for reassignment.';
            return $this->jsonStatusResponse($this->responseFactory, false, $errMsg, null, 400);
        }

        $remote = $this->resolveRemoteInstance($request, $ctx);
        $okMsg = 'Structure reallocated and deleted successfully.';
        $ep = sprintf('/structure/%d/reassign', $id);

        return $remote !== null
            ? $this->proxyRemotePost($remote, $ep, ['target_id' => $targetId], $okMsg)
            : $this->executeLocalReassignAndDelete($request, $ctx, $id, $targetId, $okMsg);
    }

    private function executeLocalReassignAndDelete(
        ServerRequestInterface $request, ?PermissionContext $ctx, int $id, int $targetId, string $okMsg
    ): ResponseInterface {
        $scoped = $this->forRequest($request, $ctx);
        $denied = $this->authorizeNodeRecord($scoped, $request, $ctx, $id, 'delete')
            ?? $this->authorizeNodeRecord($scoped, $request, $ctx, $targetId, 'edit');
        if ($denied !== null) {
            return $denied;
        }

        try {
            $scoped->reassignmentService->reassignAndRemoveStructure($id, $targetId);
            return $this->jsonStatusResponse($this->responseFactory, true, $okMsg);
        } catch (Exception $e) {
            error_log('[StructureApiController] reassignAndDelete failed: ' . $e->getMessage());
            $errMsg = 'Unable to reassign and delete structure unit.';
            return $this->jsonStatusResponse($this->responseFactory, false, $errMsg, null, 422);
        }
    }

    public function users(
        int $id,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $ctx = null
    ): ResponseInterface {
        if (($denied = $this->authorizeStructure($request, $ctx)) !== null) {
            return $denied;
        }
        $remote = $this->resolveRemoteInstance($request, $ctx);
        if ($remote !== null) {
            $ep = sprintf('/structure/%d/users', $id);
            return $this->proxyRemoteGet($remote, $ep, [], 'Assigned users fetched successfully');
        }
        $scoped = $this->forRequest($request, $ctx);
        $nodeDenied = $this->authorizeNodeRecord($scoped, $request, $ctx, $id, 'read');

        return $nodeDenied ?? $this->jsonStatusResponse(
            $this->responseFactory,
            true,
            'Assigned users fetched successfully',
            $scoped->membershipRepo->getStructureUsers($id)
        );
    }

    public function syncUsers(
        ServerRequestInterface $request,
        int $id,
        ?PermissionContext $ctx = null
    ): ResponseInterface {
        if (($denied = $this->authorizeStructure($request, $ctx, 'edit')) !== null) {
            return $denied;
        }

        $body = is_array($request->getParsedBody()) ? $request->getParsedBody() : [];
        $rawUserIds = $body['user_ids'] ?? [];
        $userIds = is_array($rawUserIds) ? array_values(array_filter(array_map('intval', $rawUserIds))) : [];

        $remote = $this->resolveRemoteInstance($request, $ctx);
        if ($remote !== null) {
            $ep = sprintf('/structure/%d/users', $id);
            return $this->proxyRemotePost($remote, $ep, ['user_ids' => $userIds], 'Assigned users synchronized');
        }

        return $this->executeLocalSyncUsers($request, $ctx, $id, $userIds);
    }

    /** @param list<int> $userIds */
    private function executeLocalSyncUsers(
        ServerRequestInterface $request,
        ?PermissionContext $ctx,
        int $id,
        array $userIds
    ): ResponseInterface {
        $scoped = $this->forRequest($request, $ctx);
        $nodeDenied = $this->authorizeNodeRecord($scoped, $request, $ctx, $id, 'edit');
        if ($nodeDenied !== null) {
            return $nodeDenied;
        }
        if ($userIds === [] && ($scoped->reassignmentService->canDeleteStructure($id)['record_count'] ?? 0) > 0) {
            $msg = 'Cannot remove all users from a structure node that owns active records.';
            return $this->jsonStatusResponse($this->responseFactory, false, $msg, null, 409);
        }
        $scoped->membershipRepo->syncStructureUsers($id, $userIds);

        return $this->jsonStatusResponse($this->responseFactory, true, 'Assigned users synchronized successfully');
    }

    public function mapPoints(
        int $currentId = 0,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $ctx = null
    ): ResponseInterface {
        if (($denied = $this->authorizeStructure($request, $ctx)) !== null) {
            return $denied;
        }
        $remote = $this->resolveRemoteInstance($request, $ctx);
        if ($remote !== null) {
            $query = ['current_id' => $currentId];
            return $this->proxyRemoteGet($remote, '/structure/map-points', $query, self::MSG_MAP_POINTS_FETCHED);
        }
        $scoped = $this->forRequest($request, $ctx);
        $points = $scoped->structureRepo !== null
            ? (new \App\Modules\Structure\Application\Service\StructureMapPointFormatter())
                ->collectActiveMapPoints($scoped->structureRepo->findAllActive(), $currentId)
            : [];

        return $this->jsonStatusResponse($this->responseFactory, true, self::MSG_MAP_POINTS_FETCHED, $points);
    }
}
