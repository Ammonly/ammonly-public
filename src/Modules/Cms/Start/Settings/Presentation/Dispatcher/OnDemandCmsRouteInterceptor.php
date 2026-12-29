<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\WebRouteRateLimiter;
use App\Core\Sync\Vault\Application\Service\OnDemandVaultReadService;
use App\Core\Sync\Vault\Domain\Model\OnDemandLeaseContext;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Modules\Cms\Start\Settings\Presentation\Web\CmsSharedGrantWebController;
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
 * Centralized Storefront Route Interceptor for `On-Demand` Residency Enforcement:
 * 1. Gates `/api/v1/cms/account/{orders,tickets}*` reads through `OnDemandVaultReadService`.
 * 2. Gates `/cms/account/*` Web ERP/order/ticket/inquiry/quote/asset reads through `OnDemandVaultReadService`.
 * 3. Serves `GET /htmx/vault/hydration-status` polling partial (emitting `HX-Refresh: true` when `ready`).
 * 4. Dispatches stateless dedicated share links (`/s/{envelope}`, `/unlock`, `/submit`, `/download`).
 *
 * @package App\Modules\Cms\Start\Settings\Presentation\Dispatcher
 */
final readonly class OnDemandCmsRouteInterceptor
{
    private const string TEMPLATE_HYDRATION_PENDING = 'cms/vault/hydration_pending.twig';
    private const string TEMPLATE_HYDRATION_BANNER = 'cms/vault/_hydration_banner.twig';
    private const string CACHE_NO_STORE = 'no-store, private';

    public function __construct(
        private OnDemandVaultReadService $vaultReadService,
        private CmsSharedGrantWebController $sharedGrantController,
        private CmsCustomerSessionManager $sessionManager,
        private Environment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?SessionInterface $session = null,
        private ?MiddlewareInterface $csrfMiddleware = null,
    ) {
    }

    public function interceptApi(
        string $path,
        string $method,
        ServerRequestInterface &$request,
    ): ?ResponseInterface {
        $isEphemeralAccountGet = $method === 'GET'
            && (str_starts_with($path, '/api/v1/cms/account/orders')
                || str_starts_with($path, '/api/v1/cms/account/tickets'));
        $customerId = $isEphemeralAccountGet
            ? $this->sessionManager->getAuthenticatedCustomerId($request, $this->session)
            : null;
        $state = $isEphemeralAccountGet
            ? $this->vaultReadService->inspectSessionHydration(CmsTierContext::tier(), $this->session, $customerId)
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
            return WebRouteRateLimiter::checkOrReject($request, $this->responseFactory, 'shop_vault_poll', 90)
                ?? $this->handleHtmxHydrationPoll($request);
        }
        if (str_starts_with($normPath, '/s/')) {
            return $this->dispatchSharedGrantRoute($normPath, $method, $request);
        }

        return $this->guardCustomerAccountWebRead($normPath, $method, $request);
    }

    private function dispatchSharedGrantRoute(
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
                ? (WebRouteRateLimiter::checkOrReject($request, $this->responseFactory, 'shop_share_view', 30)
                    ?? $ctrl->view($request, $envelope))
                : $this->methodNotAllowed('GET'),
            'download' => $method === 'GET'
                ? (WebRouteRateLimiter::checkOrReject($request, $this->responseFactory, 'shop_share_dl', 20)
                    ?? $ctrl->download($request, $envelope))
                : $this->methodNotAllowed('GET'),
            'unlock' => $method === 'POST'
                ? (WebRouteRateLimiter::checkOrReject($request, $this->responseFactory, 'shop_share_unlock', 10)
                    ?? $this->withCsrf($request, static fn(ServerRequestInterface $r): ResponseInterface =>
                        $ctrl->unlock($r, $envelope)))
                : $this->methodNotAllowed('POST'),
            default => $method === 'POST'
                ? (WebRouteRateLimiter::checkOrReject($request, $this->responseFactory, 'shop_share_submit', 10)
                    ?? $this->withCsrf($request, static fn(ServerRequestInterface $r): ResponseInterface =>
                        $ctrl->submit($r, $envelope)))
                : $this->methodNotAllowed('POST'),
        };
    }

    private function guardCustomerAccountWebRead(
        string $normPath,
        string $method,
        ServerRequestInterface &$request,
    ): ?ResponseInterface {
        $customerId = $this->requiresAccountSessionHydration($normPath, $method)
            ? $this->sessionManager->getAuthenticatedCustomerId($request, $this->session)
            : null;
        if ($customerId === null || $customerId <= 0) {
            return null;
        }

        $state = $this->vaultReadService->inspectSessionHydration(CmsTierContext::tier(), $this->session, $customerId);
        if (!$state['on_demand'] || $state['allowed']) {
            if ($state['on_demand'] && $state['lease'] instanceof OnDemandLeaseContext) {
                $request = $request->withAttribute('on_demand_lease_context', $state['lease']);
            }

            return null;
        }

        return $state['status'] === 'unauthenticated'
            ? $this->terminateStaleSessionAndRedirect($request)
            : $this->renderAccountHydrationPendingPage($request, $state['status'], $state['lease']);
    }

    private function terminateStaleSessionAndRedirect(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->session !== null) {
            $this->sessionManager->logout($this->session, $request);
        }
        $loginPath = $this->resolveShopBasePrefix($request) . '/login';

        return $this->responseFactory->createResponse(302)->withHeader('Location', $loginPath);
    }

    private function renderAccountHydrationPendingPage(
        ServerRequestInterface $request,
        string $status,
        ?OnDemandLeaseContext $lease,
    ): ResponseInterface {
        $statusCode = $status === 'denied' ? 429 : 200;
        $html = $this->twig->render(self::TEMPLATE_HYDRATION_PENDING, [
            'shop_base'        => $this->resolveShopBasePrefix($request),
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
        $queryLease = trim((string) ($request->getQueryParams()['lease'] ?? ''));
        $lease = $this->resolveAuthorizedPolledLease($request, $queryLease);
        $status = $this->resolveLeaseStatusString($lease);
        if ($status === 'ready') {
            return $this->responseFactory->createResponse(200)
                ->withHeader('HX-Refresh', 'true')
                ->withHeader('Cache-Control', self::CACHE_NO_STORE);
        }

        $html = $this->twig->render(self::TEMPLATE_HYDRATION_BANNER, [
            'shop_base'        => $this->resolveShopBasePrefix($request),
            'hydration_status' => $status,
            'lease_uuid'       => $lease?->leaseUuid,
            'denial_reason'    => $lease?->denialReason,
        ]);
        $res = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'text/html; charset=UTF-8')
            ->withHeader('Cache-Control', self::CACHE_NO_STORE);
        $res->getBody()->write($html);

        return $res;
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
        string $queryLease,
    ): ?OnDemandLeaseContext {
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
        if ($queryLease === '' && $customerId !== null && $customerId > 0) {
            return $this->vaultReadService->inspectSessionHydration(
                CmsTierContext::tier(),
                $this->session,
                $customerId
            )['lease'];
        }
        $candidate = $queryLease !== ''
            ? $this->vaultReadService->findLeaseByUuid(CmsTierContext::tier(), $queryLease)
            : null;
        if ($candidate === null) {
            return null;
        }

        return $this->isCandidateLeaseOwnedByCaller($candidate, $customerId) ? $candidate : null;
    }

    private function isCandidateLeaseOwnedByCaller(OnDemandLeaseContext $candidate, ?int $customerId): bool
    {
        if ($candidate->actorId !== null) {
            return $customerId !== null && $candidate->actorId === $customerId;
        }
        $isActive = $this->session !== null && $this->session->isActive();
        $rawSid = $isActive ? (string) ($this->session->getId() ?? '') : '';

        return $candidate->sessionIdHash === null
            || ($rawSid !== '' && hash_equals($candidate->sessionIdHash, hash('sha256', $rawSid)));
    }

    private function requiresAccountSessionHydration(string $normPath, string $method): bool
    {
        if ($method !== 'GET' || ($normPath !== '/account' && !str_starts_with($normPath, '/account/'))) {
            return false;
        }
        foreach (['/account/profile', '/account/wishlist', '/account/verify-email'] as $localPath) {
            if ($normPath === $localPath || str_starts_with($normPath, $localPath . '/')) {
                return false;
            }
        }

        return true;
    }

    private function resolveShopBasePrefix(ServerRequestInterface $request): string
    {
        $path = $request->getUri()->getPath();

        return ($path === '/cms' || str_starts_with($path, '/cms/')) ? '/cms' : '';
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
