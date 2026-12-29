<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Directory\BrowserExtension\Application\Service\BrowserExtensionOriginResolver;
use App\Modules\Workspace\Directory\BrowserExtension\Domain\Contract\BrowserExtensionFeaturePolicyInterface;
use App\Modules\Workspace\Directory\BrowserExtension\Domain\Exception\BrowserExtensionException;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Enforces interactive non-impersonated session authentication, trusted origin resolution,
 * and CBAC capture/create capabilities across CRM (`tier_id = 3`) and Helpdesk (`tier_id = 2`).
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Presentation\Api
 */
final readonly class BrowserExtensionSessionAuthorizer
{
    use ApiResponseTrait;

    public const string ERR_FORBIDDEN = 'Browser extension access is disabled or not permitted for this profile.';
    private BrowserExtensionOriginResolver $originResolver;

    public function __construct(
        private BrowserExtensionFeaturePolicyInterface $featurePolicy,
        private PermissionGuard $permissionGuard,
        private SessionInterface $session,
        private ResponseFactoryInterface $factory,
        ?BrowserExtensionOriginResolver $originResolver = null,
    ) {
        $this->originResolver = $originResolver ?? new BrowserExtensionOriginResolver();
    }

    /**
     * @return array{0: ?PermissionContext, 1: string, 2: ?ResponseInterface}
     */
    public function authorize(ServerRequestInterface $request): array
    {
        $attrCtx = $request->getAttribute(PermissionContext::class) ?? $request->getAttribute('permission_context');
        $ctx = $attrCtx instanceof PermissionContext
            ? $attrCtx
            : (new PermissionContextFactory($this->session))->createFromRequest($request);

        $denied = match (true) {
            !$ctx->isAuthenticated() || $ctx->actorUserId <= 0 || !$this->session->has('user')
                => $this->jsonError($this->factory, 'Authentication required.', 401),
            $request->getAttribute('api_key') !== null || $this->session->has('impersonator_user')
                => $this->jsonError($this->factory, 'Interactive non-impersonated session required.', 403),
            !$this->isPermittedTierActor($ctx)
                => $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403),
            default => null,
        };
        if ($denied !== null) {
            return [null, '', $denied];
        }

        try {
            return [$ctx, $this->originResolver->resolveOrigin($request), null];
        } catch (BrowserExtensionException $e) {
            return [null, '', $this->jsonError($this->factory, $e->getMessage(), 400)];
        }
    }

    public function releaseSessionLock(): void
    {
        if ($this->session->isActive()) {
            $this->session->close();
        }
    }

    private function isPermittedTierActor(PermissionContext $ctx): bool
    {
        $actorTier = AppTier::tryFromTierId($ctx->actorTierId);
        $targetModule = match (true) {
            $actorTier !== null && $actorTier->hasCapability('company_isolation') => 'tickets',
            $actorTier !== null && $actorTier->hasCapability('workspace') =>
                BrowserExtensionFeaturePolicyInterface::MODULE_CONTACTS,
            default => '',
        };
        if ($targetModule === '' || !$this->featurePolicy->isFeatureEnabled()) {
            return false;
        }

        return $this->permissionGuard->canAction(
            $ctx,
            BrowserExtensionFeaturePolicyInterface::ACTION_CAPTURE,
            $targetModule
        ) && $this->permissionGuard->canAction($ctx, 'create', $targetModule);
    }
}
