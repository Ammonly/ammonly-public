<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Catalog\PricingLookup\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Catalog\PricingLookup\Application\Service\UserPricingLookupService;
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
 * @package App\Modules\Workspace\Catalog\PricingLookup\Presentation\Api
 */
final readonly class UserPricingLookupApiController
{
    use ApiResponseTrait;

    private const string ERR_AUTH_REQUIRED = 'Authentication required.';

    private UserPricingLookupService $lookupService;

    public function __construct(
        object $pricingLookup,
        private Psr17Factory $psr17Factory,
        ?string $prefix = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        $this->lookupService = UserPricingLookupService::fromSource($pricingLookup, $prefix);
    }

    /**
     * Returns list of active tax rates for user pricing calculations.
     */
    public function getActiveTaxes(
        ServerRequestInterface $request,
        ?PermissionContext $ctx = null
    ): ResponseInterface {
        [$effectiveCtx, $denied] = $this->authorizeLookup($request, $ctx, 'taxes');
        if ($denied !== null || $effectiveCtx === null) {
            return $denied ?? $this->jsonError($this->psr17Factory, self::ERR_AUTH_REQUIRED, 401);
        }

        return $this->jsonResponse($this->psr17Factory, [
            'success' => true,
            'scope'   => $this->lookupService->scope(),
            'data'    => $this->lookupService->getActiveTaxes($effectiveCtx),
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
        if ($denied !== null || $effectiveCtx === null) {
            return $denied ?? $this->jsonError($this->psr17Factory, self::ERR_AUTH_REQUIRED, 401);
        }

        return $this->jsonResponse($this->psr17Factory, [
            'success' => true,
            'scope'   => $this->lookupService->scope(),
            'data'    => $this->lookupService->getActiveDiscounts($effectiveCtx),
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
            return [null, $this->jsonError($this->psr17Factory, self::ERR_AUTH_REQUIRED, 401)];
        }

        $allowed = $this->lookupService->canLookup($this->permissionGuard, $effectiveCtx, $moduleName);
        $denied = $allowed ? null : $this->jsonError($this->psr17Factory, 'Access denied to pricing lookup.', 403);

        return [$effectiveCtx, $denied];
    }
}
