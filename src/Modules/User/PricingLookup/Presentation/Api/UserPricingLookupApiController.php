<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\PricingLookup\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\User\PricingLookup\Domain\Repository\PricingLookupRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * User Pricing Lookup REST API Controller.
 *
 * Provides read-only lookups for active taxes and discounts to authorized SaaS consumers,
 * enforcing CBAC `canView` + `canRecord` gates.
 *
 * @package App\Modules\User\PricingLookup\Presentation\Api
 */
final readonly class UserPricingLookupApiController
{
    use ApiResponseTrait;

    private string $scope;

    public function __construct(
        private PricingLookupRepositoryInterface $repository,
        private Psr17Factory $psr17Factory,
        ?string $prefix = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        $this->scope = $prefix === AppTier::helpdesk()->prefix() ? 'helpdesk' : 'user';
    }

    /**
     * Returns list of active tax rates for user pricing calculations.
     */
    public function getActiveTaxes(
        ServerRequestInterface $request,
        ?PermissionContext $ctx = null
    ): ResponseInterface {
        [$effectiveCtx, $denied] = $this->authorizeLookup($request, $ctx, 'taxes');
        if ($denied !== null) {
            return $denied;
        }

        $taxes = $this->repository->getActiveTaxes($effectiveCtx);

        return $this->jsonResponse($this->psr17Factory, [
            'success' => true,
            'scope'   => $this->scope,
            'data'    => $taxes,
        ]);
    }

    /**
     * Returns list of active discounts for user pricing calculations.
     */
    public function getActiveDiscounts(
        ServerRequestInterface $request,
        ?PermissionContext $ctx = null
    ): ResponseInterface {
        [$effectiveCtx, $denied] = $this->authorizeLookup($request, $ctx, 'discounts');
        if ($denied !== null) {
            return $denied;
        }

        $discounts = $this->repository->getActiveDiscounts($effectiveCtx);

        return $this->jsonResponse($this->psr17Factory, [
            'success' => true,
            'scope'   => $this->scope,
            'data'    => $discounts,
        ]);
    }

    /**
     * @return array{0: ?PermissionContext, 1: ?ResponseInterface}
     */
    private function authorizeLookup(
        ServerRequestInterface $request,
        ?PermissionContext $ctx,
        string $moduleName
    ): array {
        $attrCtx = $request->getAttribute(PermissionContext::class) ?? $request->getAttribute('permission_context');
        $effectiveCtx = $ctx ?? ($attrCtx instanceof PermissionContext ? $attrCtx : null);

        if ($effectiveCtx === null || !$effectiveCtx->isAuthenticated()) {
            return [null, $this->jsonError($this->psr17Factory, 'Authentication required.', 401)];
        }

        if ($this->permissionGuard === null) {
            return [null, $this->jsonError($this->psr17Factory, 'Access denied to pricing lookup.', 403)];
        }

        $allowed = $this->permissionGuard->canView($effectiveCtx, $moduleName)
            || $this->permissionGuard->canView($effectiveCtx, 'pricing_lookup')
            || $this->permissionGuard->canTool($effectiveCtx, 'pricing_lookup');
        $denied = $allowed ? null : $this->jsonError($this->psr17Factory, 'Access denied to pricing lookup.', 403);

        return [$effectiveCtx, $denied];
    }
}
