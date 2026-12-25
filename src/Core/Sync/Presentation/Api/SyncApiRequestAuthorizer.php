<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cache\Adapter\ApcuWithFileFallbackCache;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Cryptography\NonceCacheInterface;
use App\Core\Security\Cryptography\Psr16NonceCache;
use App\Core\Sync\Domain\Repository\SyncProfileRepositoryInterface;
use App\Core\Sync\Infrastructure\Security\SyncPeerHmacSigner;
use App\Core\Sync\Presentation\Api\Dto\SyncRecordRequestDto;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Cache\File\FileCache;

/**
 * Authorizes inbound synchronization API requests via fail-closed CBAC and HMAC peer replay checks.
 *
 * @package App\Core\Sync\Presentation\Api
 */
final readonly class SyncApiRequestAuthorizer
{
    use ApiResponseTrait;

    private const string ERR_UNAUTHENTICATED = 'Authentication required for synchronization API.';
    private const string ERR_FORBIDDEN = 'Forbidden: Synchronization permission required.';
    private const string MODULE_SYNC_MONITOR = 'sync_monitor';
    private const string MODULE_SYNC_PROFILES = 'sync_profiles';

    /** @var array<string, list<string>> */
    private const array CLUSTER_PEER_MODULE_ALLOWLIST = [
        'crm' => [
            'companies', 'contacts', 'tickets', 'comments', 'documents',
            'work_time', 'emails', 'sold_items', 'knowledge_base',
            'orders', 'newsletter', 'forms', 'inquiries', 'carts', 'reviews',
        ],
        'helpdesk' => [
            'companies', 'contacts', 'tickets', 'comments', 'documents',
            'work_time', 'emails', 'sold_items', 'knowledge_base',
        ],
        'shop' => [
            'shop_orders', 'orders', 'shop_newsletter', 'shop_forms', 'forms', 'shop_inquiries',
            'shop_cart', 'shop_carts', 'inquiries', 'carts', 'shop_contacts', 'shop_companies',
            'shop_ticket', 'shop_tickets', 'shop_ticket_comment', 'shop_ticket_comments',
            'shop_return', 'shop_returns', 'shop_customer', 'shop_customers',
            'shop_complaint', 'shop_complaints', 'shop_complaint_comment', 'shop_complaint_comments',
            'shop_quote', 'shop_quotes', 'shop_appointment', 'shop_appointments',
            'shop_review', 'shop_reviews', 'reviews',
        ],
    ];

    /** @var list<string> */
    private const array CLUSTER_PEER_OPERATIONS = ['create', 'update', 'delete'];

    private ClusterPeerKeyStore $peerKeyStore;
    private NonceCacheInterface $nonceCache;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?SyncProfileRepositoryInterface $profileRepo = null,
        ?ClusterPeerKeyStore $peerKeyStore = null,
        ?NonceCacheInterface $nonceCache = null,
    ) {
        $this->peerKeyStore = $peerKeyStore ?? new ClusterPeerKeyStore();
        $nonceDir = $this->peerKeyStore->getClusterDirectory() . '/sync_nonces';
        $fileCache = (new FileCache($nonceDir))->withDirectoryLevel(0);
        $this->nonceCache = $nonceCache ?? new Psr16NonceCache(
            new ApcuWithFileFallbackCache($fileCache),
            $nonceDir
        );
    }

    public function hasAuthType(ServerRequestInterface $request): bool
    {
        $authType = $request->getAttribute('auth_type');

        return is_string($authType) && trim($authType) !== '';
    }

    public function authorize(
        ServerRequestInterface $request,
        bool $allowClusterSyncScope,
        bool $isMutating = true,
        ?SyncRecordRequestDto $recordDto = null,
    ): ?ResponseInterface {
        if (!$this->hasAuthType($request)) {
            return $this->jsonError($this->responseFactory, self::ERR_UNAUTHENTICATED, 401);
        }

        $authType = (string) $request->getAttribute('auth_type');
        if ($authType === 'token') {
            return $this->authorizeTokenSync($request, $allowClusterSyncScope, $isMutating, $recordDto);
        }

        return $this->authorizeContextSync($request, $isMutating);
    }

    private function authorizeTokenSync(
        ServerRequestInterface $request,
        bool $allowClusterSyncScope,
        bool $isMutating,
        ?SyncRecordRequestDto $recordDto,
    ): ?ResponseInterface {
        $scopes = $request->getAttribute('scopes');
        $scopeList = is_array($scopes) ? $scopes : [];
        if (in_array('system', $scopeList, true)) {
            return null;
        }

        if (in_array('cluster:sync', $scopeList, true) && !in_array('*', $scopeList, true)) {
            return $this->authorizeClusterPeerSync($request, $allowClusterSyncScope, $recordDto);
        }

        $hasSyncScope = in_array('*', $scopeList, true)
            || in_array('sync', $scopeList, true)
            || in_array('sync:write', $scopeList, true)
            || (!$isMutating && in_array('sync:read', $scopeList, true));

        return $hasSyncScope
            ? $this->authorizeContextSync($request, $isMutating)
            : $this->jsonError($this->responseFactory, 'Forbidden: Missing synchronization API scope.', 403);
    }

    private function authorizeClusterPeerSync(
        ServerRequestInterface $request,
        bool $allowClusterSyncScope,
        ?SyncRecordRequestDto $recordDto,
    ): ?ResponseInterface {
        $actorTierId = (int) $request->getAttribute('actor_tier_id', 0);
        $actorTier = $actorTierId > 0 ? AppTier::tryFromTierId($actorTierId) : null;
        $isPeerMatch = $allowClusterSyncScope
            && $recordDto !== null
            && $actorTier !== null
            && $this->isClusterPeerRequestPermitted($actorTier, $recordDto)
            && $this->isClusterPeerSignatureValid($request, $actorTier);

        return $isPeerMatch
            ? null
            : $this->jsonError(
                $this->responseFactory,
                'Forbidden: cluster sync token or HMAC signature rejected for inbound peer sync.',
                403
            );
    }

    private function isClusterPeerSignatureValid(ServerRequestInterface $request, AppTier $actorTier): bool
    {
        $signingKey = $this->peerKeyStore->resolvePairedSigningKey($actorTier);
        if ($signingKey === null || $signingKey === '') {
            return false;
        }

        return SyncPeerHmacSigner::verifyRequest(
            $request,
            $signingKey,
            nonceCache: $this->nonceCache
        );
    }

    private function isClusterPeerRequestPermitted(AppTier $actorTier, SyncRecordRequestDto $recordDto): bool
    {
        $expectedSource = strtolower(trim($recordDto->sourceTier));
        $operation = strtolower(trim($recordDto->operation));
        $module = trim($recordDto->module);
        $allowedModules = self::CLUSTER_PEER_MODULE_ALLOWLIST[$expectedSource] ?? [];
        if (
            $expectedSource === ''
            || $actorTier->value !== $expectedSource
            || !in_array($module, $allowedModules, true)
            || !in_array($operation, self::CLUSTER_PEER_OPERATIONS, true)
        ) {
            return false;
        }

        if ($this->profileRepo !== null && $recordDto->profileId !== null) {
            $profile = $this->profileRepo->findById($recordDto->profileId);

            return $profile !== null && $profile->isActive;
        }

        return true;
    }

    private function authorizeContextSync(ServerRequestInterface $request, bool $isMutating): ?ResponseInterface
    {
        $ctxAttr = $request->getAttribute('permission_context');
        $context = $ctxAttr instanceof PermissionContext
            ? $ctxAttr
            : $this->contextFactory?->createFromRequest($request);
        if (!$context instanceof PermissionContext || !$context->isAuthenticated()) {
            return $this->jsonError($this->responseFactory, self::ERR_UNAUTHENTICATED, 401);
        }

        if ($this->permissionGuard === null) {
            return $this->jsonError($this->responseFactory, self::ERR_FORBIDDEN, 403);
        }

        $allowed = $isMutating
            ? $this->canMutateSync($context)
            : $this->canReadSync($context);

        return $allowed ? null : $this->jsonError($this->responseFactory, self::ERR_FORBIDDEN, 403);
    }

    private function canMutateSync(PermissionContext $context): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }

        return $this->permissionGuard->canAction($context, 'edit', self::MODULE_SYNC_MONITOR)
            || $this->permissionGuard->canAction($context, 'edit', self::MODULE_SYNC_PROFILES)
            || $this->permissionGuard->canTool($context, 'system_console');
    }

    private function canReadSync(PermissionContext $context): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }

        return $this->canMutateSync($context)
            || $this->permissionGuard->canView($context, self::MODULE_SYNC_MONITOR)
            || $this->permissionGuard->canView($context, 'module', self::MODULE_SYNC_MONITOR)
            || $this->permissionGuard->canView($context, self::MODULE_SYNC_PROFILES)
            || $this->permissionGuard->canView($context, 'module', self::MODULE_SYNC_PROFILES);
    }
}
