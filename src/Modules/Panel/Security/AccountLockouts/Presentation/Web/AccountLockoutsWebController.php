<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountLockoutConsoleService;
use App\Modules\Panel\Security\AccountLockouts\Domain\Model\AccountLockout;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Renders the administrative dashboard for monitoring and managing account lockouts.
 */
final readonly class AccountLockoutsWebController
{
    private const string CONTENT_TYPE_HTML = 'text/html; charset=utf-8';

    public function __construct(
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private AccountLockoutConsoleService $consoleService,
        private ?PermissionGuard $permissionGuard = null,
        private ?AppTier $activeTier = null,
        private ?SessionInterface $session = null,
    ) {
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isAuthorized($request)) {
            $denied = $this->responseFactory->createResponse(403);
            $denied->getBody()->write('Forbidden');

            return $denied->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
        }

        $queryParams = $request->getQueryParams();
        $statusFilter = (string) ($queryParams['status'] ?? 'active');
        $search = (string) ($queryParams['search'] ?? '');
        $effectiveLevel = SystemLevelResolver::resolveEffectiveLevel(null);
        $activeTier = AppTier::tryFromProfile($effectiveLevel) ?? AppTier::controlPlane();

        $overview = $this->consoleService->getLockoutsOverview(
            tier: $activeTier,
            statusFilter: $statusFilter,
            search: $search,
            limit: 50,
            includeActiveCount: true
        );

        return (new \App\Core\Engine\Presentation\Web\Support\CentralModuleWorkspaceRenderer(
            $this->twig,
            $this->responseFactory
        ))->renderStandaloneWorkspace($request, 'account_lockouts', 'security/lockouts_index.twig', [
            'items'         => $overview['items'],
            'total_count'   => $overview['total_count'],
            'active_count'  => $overview['active_count'],
            'active_tier'   => $activeTier->value,
            'current_level' => $activeTier->value,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function formatLockoutRow(AccountLockout $lockout, ?AppTier $tier = null): array
    {
        return $this->consoleService->formatLockoutRow($lockout, $tier);
    }

    private function isAuthorized(ServerRequestInterface $request): bool
    {
        if (!$this->resolveRequestTier($request)->isControlPlane()) {
            return false;
        }

        $rawCtx = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE)
            ?? $request->getAttribute('permission_context');
        $session = $this->session ?? SecurityAndTemplateConfigurator::getActiveSession();
        if ($rawCtx instanceof PermissionContext) {
            $ctx = $rawCtx;
        } else {
            $ctx = $session !== null ? (new PermissionContextFactory($session))->createFromRequest($request) : null;
        }

        $cannotView = $ctx === null
            || !$ctx->isAuthenticated()
            || $ctx->actorTierId !== AppTier::controlPlane()->tierId()
            || $this->permissionGuard === null;
        if ($cannotView) {
            return false;
        }

        return $this->permissionGuard->canView($ctx, 'account_lockouts')
            || $this->permissionGuard->canView($ctx, 'security_lockouts')
            || $this->permissionGuard->canTool($ctx, 'security_lockouts');
    }

    private function resolveRequestTier(ServerRequestInterface $request): AppTier
    {
        $attr = $request->getAttribute('tier') ?? $request->getAttribute('request_tier');
        if ($attr instanceof AppTier) {
            return $attr;
        }
        $parsed = (is_string($attr) && $attr !== '') ? AppTier::tryFromProfile($attr) : null;

        return $parsed
            ?? $this->activeTier
            ?? (new TierPrefixResolver())->resolveTier($request->getUri()->getPath());
    }
}
