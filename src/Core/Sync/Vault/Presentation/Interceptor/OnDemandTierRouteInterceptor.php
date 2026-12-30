<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Presentation\Interceptor;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\WebRouteRateLimiter;
use App\Core\Security\Identity\TierPortalSessionManager;
use App\Core\Sync\Vault\Application\Service\OnDemandVaultReadService;
use App\Core\Sync\Vault\Domain\Model\OnDemandLeaseContext;
use App\Core\Sync\Vault\Presentation\Web\TierSharedGrantWebController;
use App\Core\Tier\Application\Service\ActiveTierContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
use Closure;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Twig\Environment;
use Yiisoft\Session\SessionInterface;

/**
 * Centralized multi-tier `On-Demand` Residency & Shared-Grant Route Interceptor:
 * 1. Gates `/api/v1/{tier}/account/{orders,tickets,invoices,quotes,contracts,assets,inquiries}*` reads/mutations.
 * 2. Gates `/{tier}/account/*` Web portal ERP reads through `OnDemandVaultReadService`.
 * 3. Serves `GET /{tier}/htmx/vault/hydration-status` polling partial (emitting `HX-Refresh: true` when `ready`).
 * 4. Dispatches stateless dedicated share links (`/{tier}/s/{envelope}`, `/unlock`, `/submit`, `/download`).
 */
final readonly class OnDemandTierRouteInterceptor
{
    private const string TEMPLATE_HYDRATION_PENDING = 'cms/vault/hydration_pending.twig';
    private const string TEMPLATE_HYDRATION_BANNER = 'cms/vault/_hydration_banner.twig';
    private const string CACHE_NO_STORE = 'no-store, private';
    private const array SESSION_HEADER_CACHE_KEYS = [
        'cms_header_badge_counts',
        'cms_header_wishlist_count',
        'cms_auth_menus_cache',
    ];

    /**
     * @param ?Closure(SessionInterface, ServerRequestInterface): void $onStaleSessionLogout
     */
    public function __construct(
        private OnDemandVaultReadService $vaultReadService,
        private TierSharedGrantWebController $sharedGrantController,
        private Environment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?SessionInterface $session = null,
        private ?MiddlewareInterface $csrfMiddleware = null,
        private ?AppTier $explicitTier = null,
        private ?Closure $onStaleSessionLogout = null,
    ) {
    }

    public function interceptApi(
        string $path,
        string $method,
        ServerRequestInterface &$request,
    ): ?ResponseInterface {
        $tier = $this->resolveActiveTier($request);
        $isEphemeralAccountRoute = in_array($method, ['GET', 'POST', 'PUT'], true)
            && $this->isEphemeralAccountApiPath($path, $tier);
        $actorId = $isEphemeralAccountRoute
            ? TierPortalSessionManager::resolveActorId($request, $this->session, $tier)
            : null;
        $state = $isEphemeralAccountRoute
            ? $this->vaultReadService->inspectSessionHydration($tier, $this->session, $actorId)
            : ['on_demand' => false, 'allowed' => true, 'status' => 'persistent', 'lease' => null];
        if (!$state['on_demand'] || $state['allowed']) {
            if ($state['on_demand'] && $state['lease'] instanceof OnDemandLeaseContext) {
                $request = $request->withAttribute('on_demand_lease_context', $state['lease']);
            }

            return null;
        }

        $responder = new ApiJsonResponder($this->responseFactory);

        return match ($state['status']) {
            'unauthenticated' => $responder->error('Authentication required.', 401),
            'denied'          => $responder->error('On-demand hydration denied or rate-limited.', 403),
            default           => $responder->success([
                'hydration_status' => 'pending',
                'lease_uuid'       => $state['lease']?->leaseUuid,
                'items'            => [],
            ], 202)->withHeader('Cache-Control', self::CACHE_NO_STORE),
        };
    }

    public function interceptWeb(
        string $normPath,
        string $method,
        ServerRequestInterface &$request,
    ): ?ResponseInterface {
        $isPollRoute = $normPath === '/vault/hydration-status' || $normPath === '/htmx/vault/hydration-status';
        if ($isPollRoute && $method === 'GET') {
            return WebRouteRateLimiter::checkOrReject($request, $this->responseFactory, 'tier_vault_poll', 90)
                ?? $this->handleHtmxHydrationPoll($request);
        }
        if (str_starts_with($normPath, '/s/')) {
            return $this->dispatchSharedGrantRoute($normPath, $method, $request);
        }

        return $this->guardPortalAccountWebRead($normPath, $method, $request);
    }

    public function dispatchSharedGrantRoute(
        string $normPath,
        string $method,
        ServerRequestInterface $request,
    ): ?ResponseInterface {
        if (preg_match('#^/s/([A-Za-z0-9._-]+)(/(unlock|submit|download))?$#', $normPath, $m) !== 1) {
            return null;
        }
        $envelope = $m[1];
        $subAction = $m[3] ?? 'view';
        $ctrl = $this->sharedGrantController;

        return match ($subAction) {
            'view' => $method === 'GET'
                ? (WebRouteRateLimiter::checkOrReject($request, $this->responseFactory, 'tier_share_view', 30)
                    ?? $ctrl->view($request, $envelope))
                : $this->methodNotAllowed('GET'),
            'download' => $method === 'GET'
                ? (WebRouteRateLimiter::checkOrReject($request, $this->responseFactory, 'tier_share_dl', 20)
                    ?? $ctrl->download($request, $envelope))
                : $this->methodNotAllowed('GET'),
            'unlock' => $method === 'POST'
                ? (WebRouteRateLimiter::checkOrReject($request, $this->responseFactory, 'tier_share_unlock', 10)
                    ?? $this->withCsrf($request, static fn(ServerRequestInterface $r): ResponseInterface =>
                        $ctrl->unlock($r, $envelope)))
                : $this->methodNotAllowed('POST'),
            default => $method === 'POST'
                ? (WebRouteRateLimiter::checkOrReject($request, $this->responseFactory, 'tier_share_submit', 10)
                    ?? $this->withCsrf($request, static fn(ServerRequestInterface $r): ResponseInterface =>
                        $ctrl->submit($r, $envelope)))
                : $this->methodNotAllowed('POST'),
        };
    }

    private function guardPortalAccountWebRead(
        string $normPath,
        string $method,
        ServerRequestInterface &$request,
    ): ?ResponseInterface {
        $tier = $this->resolveActiveTier($request);
        $actorId = $this->requiresAccountSessionHydration($normPath, $method)
            ? TierPortalSessionManager::resolveActorId($request, $this->session, $tier)
            : null;
        if ($actorId === null || $actorId <= 0) {
            return null;
        }

        $state = $this->vaultReadService->inspectSessionHydration($tier, $this->session, $actorId);
        if (!$state['on_demand'] || $state['allowed']) {
            if ($state['on_demand'] && $state['lease'] instanceof OnDemandLeaseContext) {
                $request = $request->withAttribute('on_demand_lease_context', $state['lease']);
            }

            return null;
        }

        return $state['status'] === 'unauthenticated'
            ? $this->terminateStaleSessionAndRedirect($request, $tier)
            : $this->renderAccountHydrationPendingPage($request, $tier, $state['status'], $state['lease']);
    }

    private function terminateStaleSessionAndRedirect(
        ServerRequestInterface $request,
        AppTier $tier,
    ): ResponseInterface {
        if ($this->session !== null) {
            if ($this->onStaleSessionLogout !== null) {
                ($this->onStaleSessionLogout)($this->session, $request);
            } elseif ($this->session->isActive()) {
                $this->session->destroy();
            }
        }
        $loginPath = $this->resolveTierBasePrefix($request, $tier) . '/login';

        return $this->responseFactory->createResponse(302)->withHeader('Location', $loginPath);
    }

    private function renderAccountHydrationPendingPage(
        ServerRequestInterface $request,
        AppTier $tier,
        string $status,
        ?OnDemandLeaseContext $lease,
    ): ResponseInterface {
        $this->invalidateCachedPortalBadges();
        $statusCode = $status === 'denied' ? 429 : 200;
        $tierBase = $this->resolveTierBasePrefix($request, $tier);
        $html = $this->twig->render(self::TEMPLATE_HYDRATION_PENDING, [
            'tier_base_path'   => $tierBase,
            'shop_base'        => $tierBase,
            'hydration_status' => $status,
            'lease_uuid'       => $lease?->leaseUuid,
            'denial_reason'    => $lease?->denialReason,
        ]);
        $res = $this->responseFactory->createResponse($statusCode)
            ->withHeader('Content-Type', 'text/html; charset=UTF-8')
            ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate, private');
        $res->getBody()->write($html);

        return $res;
    }

    private function handleHtmxHydrationPoll(ServerRequestInterface $request): ResponseInterface
    {
        $tier = $this->resolveActiveTier($request);
        $query = $request->getQueryParams();
        $queryLease = trim((string) ($query['lease'] ?? ''));
        $pollAttempt = min(30, max(1, (int) ($query['attempt'] ?? 1)));
        $lease = $this->resolveAuthorizedPolledLease($request, $tier, $queryLease);
        $status = $this->resolveLeaseStatusString($lease);
        if ($status === 'ready') {
            $this->invalidateCachedPortalBadges();

            return $this->responseFactory->createResponse(200)
                ->withHeader('HX-Refresh', 'true')
                ->withHeader('Cache-Control', self::CACHE_NO_STORE);
        }

        $tierBase = $this->resolveTierBasePrefix($request, $tier);
        $html = $this->twig->render(self::TEMPLATE_HYDRATION_BANNER, [
            'tier_base_path'   => $tierBase,
            'shop_base'        => $tierBase,
            'hydration_status' => $status,
            'lease_uuid'       => $lease?->leaseUuid,
            'denial_reason'    => $lease?->denialReason,
            'poll_attempt'     => $pollAttempt,
        ]);
        $res = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'text/html; charset=UTF-8')
            ->withHeader('Cache-Control', self::CACHE_NO_STORE);
        $res->getBody()->write($html);

        return $res;
    }

    private function invalidateCachedPortalBadges(): void
    {
        if ($this->session !== null && $this->session->isActive()) {
            foreach (self::SESSION_HEADER_CACHE_KEYS as $key) {
                $this->session->remove($key);
            }
        }
    }

    private function resolveLeaseStatusString(?OnDemandLeaseContext $lease): string
    {
        if ($lease === null || $lease->isDenied()) {
            return 'denied';
        }

        return $lease->isReady() ? 'ready' : 'pending';
    }

    private function resolveAuthorizedPolledLease(
        ServerRequestInterface $request,
        AppTier $tier,
        string $queryLease,
    ): ?OnDemandLeaseContext {
        $actorId = TierPortalSessionManager::resolveActorId($request, $this->session, $tier);
        if ($queryLease === '' && $actorId !== null && $actorId > 0) {
            return $this->vaultReadService->inspectSessionHydration($tier, $this->session, $actorId)['lease'];
        }
        $candidate = $queryLease !== ''
            ? $this->vaultReadService->findLeaseByUuid($tier, $queryLease)
            : null;
        if ($candidate === null) {
            return null;
        }

        return $this->isCandidateLeaseOwnedByCaller($candidate, $actorId) ? $candidate : null;
    }

    private function isCandidateLeaseOwnedByCaller(OnDemandLeaseContext $candidate, ?int $actorId): bool
    {
        if ($candidate->actorId !== null) {
            return $actorId !== null && $candidate->actorId === $actorId;
        }
        $isActive = $this->session !== null && $this->session->isActive();
        $rawSid = $isActive ? (string) ($this->session->getId() ?? '') : '';

        return $candidate->sessionIdHash === null
            || ($rawSid !== '' && hash_equals($candidate->sessionIdHash, hash('sha256', $rawSid)));
    }

    private function isEphemeralAccountApiPath(string $path, AppTier $tier): bool
    {
        $base = '/api/v1/' . $tier->folderName() . '/account/';

        return array_any(
            ['orders', 'tickets', 'invoices', 'quotes', 'contracts', 'assets', 'inquiries'],
            static fn(string $seg): bool => str_starts_with($path, $base . $seg)
        );
    }

    private function requiresAccountSessionHydration(string $normPath, string $method): bool
    {
        $isAccountMethod = in_array($method, ['GET', 'POST', 'PUT'], true);
        if (!$isAccountMethod || ($normPath !== '/account' && !str_starts_with($normPath, '/account/'))) {
            return false;
        }

        return !array_any(
            ['/account/profile', '/account/wishlist', '/account/verify-email'],
            static fn(string $local): bool => $normPath === $local || str_starts_with($normPath, $local . '/')
        );
    }

    private function resolveActiveTier(ServerRequestInterface $request): AppTier
    {
        if ($this->explicitTier !== null) {
            return $this->explicitTier;
        }

        return AppTier::tryFromRequestUri($request->getUri()->getPath()) ?? ActiveTierContext::tier();
    }

    private function resolveTierBasePrefix(ServerRequestInterface $request, AppTier $tier): string
    {
        $mount = '/' . $tier->folderName();
        $path = $request->getUri()->getPath();
        if ($path === $mount || str_starts_with($path, $mount . '/')) {
            return $mount;
        }

        return ActiveTierContext::baseUri($tier, $request);
    }

    private function methodNotAllowed(string $allow): ResponseInterface
    {
        return $this->responseFactory->createResponse(405)->withHeader('Allow', $allow);
    }

    /** @param Closure(ServerRequestInterface): ResponseInterface $action */
    private function withCsrf(ServerRequestInterface $request, Closure $action): ResponseInterface
    {
        if ($this->csrfMiddleware === null) {
            return ($action)($request);
        }

        return $this->csrfMiddleware->process($request, new class ($action) implements RequestHandlerInterface {
            public function __construct(private readonly Closure $act)
            {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return ($this->act)($req);
            }
        });
    }
}
