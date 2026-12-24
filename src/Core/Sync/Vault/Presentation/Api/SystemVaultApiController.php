<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiKey;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Api\Presentation\Controller\AbstractTierApiController;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Sync\Vault\Application\DTO\SystemVaultQueryDto;
use App\Core\Sync\Vault\Application\DTO\SystemVaultVerifyGrantDto;
use App\Core\Sync\Vault\Application\Service\PersistentTierVaultQueryService;
use App\Core\Tier\Domain\Model\AppTier;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * System-Plane REST API Controller exposing scoped On-Demand Vault queries on `Persistent` Tiers:
 * - `POST /api/v1/system/vault/query`
 * - `POST /api/v1/system/vault/verify-grant`
 * - `GET /api/v1/system/vault/public-faq`
 *
 * Strictly restricted to verified `Control Plane` (`panel`) S2S subrequests / system keys.
 *
 * @package App\Core\Sync\Vault\Presentation\Api
 */
final readonly class SystemVaultApiController extends AbstractTierApiController
{
    private const string ERR_UNAUTHENTICATED = 'Authentication required for system vault API.';
    private const string ERR_FORBIDDEN = 'Forbidden: Panel system-plane authorization required.';
    private const string ERR_INVALID_TIER = 'Forbidden: System vault queries target non-On-Demand persistent tiers.';

    public function __construct(
        ResponseFactoryInterface $responseFactory,
        private PersistentTierVaultQueryService $vaultQueryService,
        ?PermissionGuard $permissionGuard = null,
    ) {
        parent::__construct($responseFactory, $permissionGuard);
    }

    public function queryCustomerVault(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizePersistentVaultTarget($request, $tier);
        if ($denied !== null || $tier === null) {
            return $denied ?? $this->jsonError($this->responseFactory, self::ERR_FORBIDDEN, 403);
        }

        $val = $this->validateDto($request, SystemVaultQueryDto::class);
        if (!$val->isValid || !$val->dto instanceof SystemVaultQueryDto) {
            return $this->jsonValidation($this->responseFactory, $val->errors);
        }

        return $this->jsonSuccess(
            $this->responseFactory,
            $this->vaultQueryService->queryCustomerScope($tier, $val->dto)
        );
    }

    public function verifyShareGrant(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizePersistentVaultTarget($request, $tier);
        if ($denied !== null || $tier === null) {
            return $denied ?? $this->jsonError($this->responseFactory, self::ERR_FORBIDDEN, 403);
        }

        $val = $this->validateDto($request, SystemVaultVerifyGrantDto::class);
        if (!$val->isValid || !$val->dto instanceof SystemVaultVerifyGrantDto) {
            return $this->jsonValidation($this->responseFactory, $val->errors);
        }

        return $this->jsonSuccess(
            $this->responseFactory,
            $this->vaultQueryService->verifyAndExtractGrant($tier, $val->dto)
        );
    }

    public function listPublicProductFaq(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizePersistentVaultTarget($request, $tier);
        if ($denied !== null || $tier === null) {
            return $denied ?? $this->jsonError($this->responseFactory, self::ERR_FORBIDDEN, 403);
        }

        $limit = max(1, min(100, (int) ($request->getQueryParams()['limit'] ?? 50)));

        return $this->jsonSuccess(
            $this->responseFactory,
            $this->vaultQueryService->extractPublicProductFaq($tier, $limit)
        );
    }

    private function authorizePersistentVaultTarget(
        ServerRequestInterface $request,
        ?AppTier &$tier,
    ): ?ResponseInterface {
        $tier = null;
        $authErr = $this->authorizePanelSystemCaller($request);
        if ($authErr !== null) {
            return $authErr;
        }
        $resolved = $request->getAttribute('app_tier');
        if (!$resolved instanceof AppTier || $resolved->isControlPlane()) {
            return $this->jsonError($this->responseFactory, self::ERR_INVALID_TIER, 403);
        }

        $tier = $resolved;

        return null;
    }

    private function authorizePanelSystemCaller(ServerRequestInterface $request): ?ResponseInterface
    {
        if ($request->getAttribute('actor_token_verified') === true) {
            return $this->jsonError($this->responseFactory, self::ERR_FORBIDDEN, 403);
        }
        $issuer = $request->getAttribute('issuer_tier');
        $isPanel = $issuer === AppTier::panel() || $issuer === AppTier::panel()->value;
        $isVerifiedSub = $isPanel
            && ($request->getAttribute('tier_signature_verified') === true
                || $request->getAttribute('internal_subrequest') === true);
        if ($isVerifiedSub || $this->isTrustedPanelSystemToken($request)) {
            return null;
        }

        $ctx = $request->getAttribute('permission_context');
        $authType = $request->getAttribute('auth_type');
        $hasCaller = ($ctx instanceof PermissionContext && $ctx->isAuthenticated())
            || $issuer !== null
            || (is_string($authType) && trim($authType) !== '');

        return $this->jsonError(
            $this->responseFactory,
            $hasCaller ? self::ERR_FORBIDDEN : self::ERR_UNAUTHENTICATED,
            $hasCaller ? 403 : 401
        );
    }

    private function isTrustedPanelSystemToken(ServerRequestInterface $request): bool
    {
        if ($request->getAttribute('auth_type') !== 'token') {
            return false;
        }
        $scopes = $request->getAttribute('scopes');
        $scopeList = is_array($scopes) ? $scopes : [];
        $hasScope = in_array('system', $scopeList, true) || in_array('cluster:sync', $scopeList, true);
        $actorTierId = (int) $request->getAttribute('actor_tier_id', 0);
        $apiKey = $request->getAttribute('api_key');
        $isSystemKey = $apiKey === null
            || ($apiKey instanceof ApiKey && $apiKey->isSystemAccount && $apiKey->apiPlane === ApiPlane::System);

        return $hasScope && $actorTierId === AppTier::panel()->tierId() && $isSystemKey;
    }
}
