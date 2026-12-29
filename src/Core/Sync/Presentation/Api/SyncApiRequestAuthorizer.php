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
use App\Core\Sync\Application\DTO\SyncHubPayloadDto;
use App\Core\Sync\Domain\Model\SyncProfile;
use App\Core\Sync\Domain\Repository\SyncProfileRepositoryInterface;
use App\Core\Sync\Infrastructure\Security\SyncPeerHmacSigner;
use App\Core\Sync\Presentation\Api\Dto\SyncRecordRequestDto;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Model\TierDescriptor;
use App\Core\Tier\Domain\Service\TierRegistry;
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
        $module = strtolower(trim($recordDto->module));
        $desc = $this->resolvePermittedPeerDescriptor($actorTier, $recordDto, $module);
        if ($desc === null) {
            return false;
        }
        if ($this->profileRepo === null) {
            return $this->tierDescriptorAllowsPeerModule($actorTier, $desc, $module);
        }

        return $this->isPermittedByActiveProfiles($actorTier, $desc, $module, $recordDto->profileId);
    }

    private function resolvePermittedPeerDescriptor(
        AppTier $actorTier,
        SyncRecordRequestDto $recordDto,
        string $module,
    ): ?TierDescriptor {
        $expectedSource = strtolower(trim($recordDto->sourceTier));
        $operation = strtolower(trim($recordDto->operation));
        $desc = TierRegistry::descriptor($actorTier->value);
        $valid = $expectedSource !== ''
            && $actorTier->value === $expectedSource
            && !$actorTier->isControlPlane()
            && $desc !== null
            && !$desc->hasCapability('control_plane')
            && in_array($operation, self::CLUSTER_PEER_OPERATIONS, true)
            && preg_match(SyncHubPayloadDto::MODULE_PATTERN, $module) === 1
            && !in_array($module, SyncHubPayloadDto::FORBIDDEN_IDENTITY_AND_SECURITY_MODULES, true);

        return $valid ? $desc : null;
    }

    private function isPermittedByActiveProfiles(
        AppTier $actorTier,
        TierDescriptor $desc,
        string $module,
        ?int $profileId,
    ): bool {
        if ($profileId !== null) {
            $profile = $this->profileRepo?->findById($profileId);

            return $profile !== null
                && $profile->isActive
                && $this->profileIncludesTier($profile, $actorTier)
                && ($this->profileAllowsPeerModule($profile, $module)
                    || $this->tierDescriptorAllowsPeerModule($actorTier, $desc, $module));
        }
        $matchedActive = array_any(
            $this->profileRepo !== null ? $this->profileRepo->findAllActive() : [],
            fn(SyncProfile $p): bool => $p->isActive
                && $this->profileIncludesTier($p, $actorTier)
                && $this->profileAllowsPeerModule($p, $module)
        );

        return $matchedActive || $this->tierDescriptorAllowsPeerModule($actorTier, $desc, $module);
    }

    private function profileIncludesTier(SyncProfile $profile, AppTier $tier): bool
    {
        $src = AppTier::tryFromProfile($profile->sourceTier)->value ?? strtolower(trim($profile->sourceTier));
        $tgt = AppTier::tryFromProfile($profile->targetTier)->value ?? strtolower(trim($profile->targetTier));

        return $src === $tier->value || $tgt === $tier->value;
    }

    private function profileAllowsPeerModule(SyncProfile $profile, string $module): bool
    {
        foreach ($this->expandPeerModuleCandidates($module) as $candidate) {
            if ($profile->hasModule($candidate)) {
                return true;
            }
        }

        return false;
    }

    private function tierDescriptorAllowsPeerModule(AppTier $tier, TierDescriptor $desc, string $module): bool
    {
        foreach ($this->expandPeerModuleCandidates($module) as $candidate) {
            if (
                $desc->allowsOperationalModule($candidate)
                || TierAccessPolicy::isModuleOperationalOnTier($tier, $candidate)
            ) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function expandPeerModuleCandidates(string $module): array
    {
        $candidates = [$module];
        $singular = str_ends_with($module, 's') ? substr($module, 0, -1) : $module;
        $plural = str_ends_with($module, 's') ? $module : ($module . 's');
        $candidates[] = $singular;
        $candidates[] = $plural;
        $subEntityParents = [
            'cms_newsletter'         => 'cms_forms',
            'newsletter'             => 'forms',
            'cms_ticket_comment'     => 'cms_tickets',
            'cms_ticket_comments'    => 'cms_tickets',
            'cms_complaint_comment'  => 'cms_complaints',
            'cms_complaint_comments' => 'cms_complaints',
            'cms_customer'           => 'cms_contacts',
            'cms_customers'          => 'cms_contacts',
            'cms_appointment'        => 'cms_orders',
            'cms_appointments'       => 'cms_orders',
        ];
        if (isset($subEntityParents[$module])) {
            $candidates[] = $subEntityParents[$module];
        }

        return array_values(array_unique(array_filter($candidates, static fn(string $c): bool => $c !== '')));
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
