<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Middleware\CsrfMiddleware;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\GuestOnlyMiddleware;
use App\Modules\Workspace\Start\Users\Presentation\Web\AuthController;
use App\Modules\Workspace\Start\Users\Presentation\Web\Identity;
use App\Modules\Workspace\Start\Users\Presentation\Web\ImpersonationWebController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;
use App\Modules\Workspace\Start\Users\Presentation\Web\UiModeWebController;

/**
 * Route dispatcher for Authentication, Passwords, MFA and Impersonation.
 */
final readonly class AuthAndImpersonationRouteDispatcher implements ModuleRouteDispatcherInterface
{
    public function __construct(
        private ?ImpersonationWebController $impersonationWebController,
        private AuthController $authController,
        private SqlUserRepository $userRepository,
        private CurrentUser $currentUser,
        private SessionInterface $session,
        private AuthenticatedOnlyMiddleware $authMiddleware,
        private GuestOnlyMiddleware $guestMiddleware,
        private CsrfMiddleware $csrfMiddleware,
        private Psr17Factory $psr17Factory,
        private string $appProfile = 'admin',
        private ?\App\Core\Template\Application\Service\TierShellTemplateResolver $shellResolver = null,
    ) {
    }

    public function canDispatch(string $path): bool
    {
        return str_starts_with($path, '/impersonation/')
            || $path === '/settings/impersonation'
            || str_starts_with($path, '/settings/impersonation/')
            || str_starts_with($path, '/auth/impersonate/')
            || $path === '/auth/impersonate/revert'
            || $path === '/login'
            || $path === '/logout'
            || $path === '/forgot-password'
            || $path === '/reset-password'
            || $path === '/mfa/verify'
            || $path === '/switch-ui-mode'
            || $path === '/switch-theme'
            || str_starts_with($path, '/assets/theme-tokens/');
    }

    public function dispatch(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        return match (true) {
            (bool) preg_match(
                '#^/assets/theme-tokens/((?:([a-z][a-z0-9]{0,6})-)?(\d+)(?:-([a-f0-9]{6,32}))?)\.css$#',
                $path,
                $tm
            ) => (
                new \App\Core\Template\Presentation\Web\TierThemeTokensCssController(
                    $this->psr17Factory,
                    $this->shellResolver,
                    null,
                    dirname(__DIR__, 4) . '/public/assets/theme-tokens'
                )
            )->themeTokensCss($request, (int) $tm[3], ($tm[4] ?? '') !== '' ? $tm[1] : null),
            $path === '/impersonation/panel'
            || $path === '/settings/impersonation'
            || $path === '/settings/impersonation/' => $this->dispatchImpersonationPanelRoute($request),
            $path === '/impersonation/search'
            || $path === '/settings/impersonation/search-users' =>
                $this->dispatchImpersonationSearchUsersRoute($request),
            ($path === '/impersonation/save' || $path === '/settings/impersonation/save')
            && $request->getMethod() === 'POST' =>
                $this->dispatchImpersonationSaveRoute($request),
            (bool) preg_match('#^/(?:impersonation/user|auth/impersonate)/(\d+)$#', $path, $m) =>
                $this->dispatchImpersonateUserRoute((int) $m[1], $request),
            ($path === '/auth/impersonate/revert' || $path === '/impersonation/revert') =>
                $this->dispatchImpersonateRevertRoute($request),
            $path === '/logout' => $this->dispatchLogout($request),
            $path === '/login' => $this->dispatchLoginRoute($request),
            $path === '/forgot-password' => $this->dispatchForgotPasswordRoute($request),
            $path === '/reset-password' => $this->dispatchResetPasswordRoute($request),
            $path === '/mfa/verify' => $this->dispatchMfaVerifyRoute($request),
            $path === '/switch-ui-mode' => strtoupper($request->getMethod()) !== 'POST'
                ? $this->psr17Factory->createResponse(405)->withHeader('Allow', 'POST')
                : $this->processCsrf(
                    $request,
                    fn(ServerRequestInterface $req): ResponseInterface => (
                        new UiModeWebController($this->psr17Factory, $this->session)
                    )->switchMode($req)
                ),
            $path === '/switch-theme' => strtoupper($request->getMethod()) !== 'POST'
                ? $this->psr17Factory->createResponse(405)->withHeader('Allow', 'POST')
                : $this->processCsrf(
                    $request,
                    fn(ServerRequestInterface $req): ResponseInterface => (
                        new \App\Core\Theme\Presentation\Web\ThemeSwitchWebController(
                            $this->psr17Factory,
                            $this->session,
                            $this->shellResolver
                        )
                    )->switchTheme($req)
                ),
            default => null,
        };
    }

    private function dispatchImpersonationPanelRoute(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->impersonationWebController === null || !$this->isControlPlaneTier($request)) {
            return $this->psr17Factory->createResponse(404);
        }
        $ctrl = $this->impersonationWebController;

        return $this->authMiddleware->process($request, $this->toHandler($ctrl->panel(...)));
    }

    private function dispatchImpersonationSearchUsersRoute(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->impersonationWebController === null || !$this->isControlPlaneTier($request)) {
            return $this->psr17Factory->createResponse(404);
        }
        $ctrl = $this->impersonationWebController;

        return $this->authMiddleware->process($request, $this->toHandler($ctrl->searchUsers(...)));
    }

    private function dispatchImpersonationSaveRoute(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->impersonationWebController === null || !$this->isControlPlaneTier($request)) {
            return $this->psr17Factory->createResponse(404);
        }

        $ctrl = $this->impersonationWebController;
        return $this->processCsrfAndAuth(
            $request,
            static fn(ServerRequestInterface $req): ResponseInterface => $ctrl->saveGrants($req)
        );
    }

    private function dispatchImpersonateUserRoute(int $id, ServerRequestInterface $request): ResponseInterface
    {
        if ($this->impersonationWebController === null || !$this->isControlPlaneTier($request)) {
            return $this->psr17Factory->createResponse(404);
        }
        if (strtoupper($request->getMethod()) !== 'POST') {
            return $this->psr17Factory->createResponse(405)->withHeader('Allow', 'POST');
        }

        $ctrl = $this->impersonationWebController;
        return $this->processCsrfAndAuth(
            $request,
            static fn(ServerRequestInterface $req): ResponseInterface => $ctrl->impersonate($req, $id)
        );
    }

    private function isControlPlaneTier(ServerRequestInterface $request): bool
    {
        if (!AppTier::fromProfile($this->appProfile)->isControlPlane()) {
            return false;
        }

        $attr = $request->getAttribute('tier') ?? $request->getAttribute('request_tier');
        $resolvedAttrTier = match (true) {
            $attr instanceof AppTier => $attr,
            is_string($attr) && $attr !== '' => AppTier::tryFromProfile($attr),
            default => null,
        };

        return ($resolvedAttrTier ?? (new TierPrefixResolver())->resolveTier($this->appProfile))->isControlPlane();
    }

    private function dispatchImpersonateRevertRoute(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->impersonationWebController === null) {
            return $this->psr17Factory->createResponse(404);
        }
        if (strtoupper($request->getMethod()) !== 'POST') {
            return $this->psr17Factory->createResponse(405)->withHeader('Allow', 'POST');
        }

        $ctrl = $this->impersonationWebController;
        return $this->processCsrfAndAuth(
            $request,
            static fn(ServerRequestInterface $req): ResponseInterface => $ctrl->revert($req)
        );
    }

    /**
     * @param callable(ServerRequestInterface): ResponseInterface $action
     */
    private function toHandler(callable $action): RequestHandlerInterface
    {
        return new class($action) implements RequestHandlerInterface {
            /** @param callable(ServerRequestInterface): ResponseInterface $fn */
            public function __construct(private $fn)
            {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return ($this->fn)($req);
            }
        };
    }

    /**
     * @param callable(ServerRequestInterface): ResponseInterface $action
     */
    private function processCsrfAndAuth(ServerRequestInterface $request, callable $action): ResponseInterface
    {
        $inner = $this->toHandler($action);

        return $this->csrfMiddleware->process(
            $request,
            $this->toHandler(fn(ServerRequestInterface $req): ResponseInterface => $this->authMiddleware->process(
                $req,
                $inner
            ))
        );
    }

    /**
     * @param callable(ServerRequestInterface): ResponseInterface $action
     */
    private function processCsrf(ServerRequestInterface $request, callable $action): ResponseInterface
    {
        return $this->csrfMiddleware->process($request, $this->toHandler($action));
    }

    private function dispatchLogout(ServerRequestInterface $request): ResponseInterface
    {
        if (strtoupper($request->getMethod()) !== 'POST') {
            return $this->psr17Factory->createResponse(405)->withHeader('Allow', 'POST');
        }

        return $this->processCsrf(
            $request,
            fn(ServerRequestInterface $req): ResponseInterface => $this->authController->logout($req)
        );
    }

    private function dispatchLoginRoute(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->getMethod() !== 'POST') {
            return $this->guestMiddleware->process(
                $request,
                $this->toHandler(
                    fn(ServerRequestInterface $req): ResponseInterface => $this->authController->loginForm(
                        request: $req
                    )
                )
            );
        }

        return \App\Core\Security\Http\WebRouteRateLimiter::checkOrReject(
            $request,
            $this->psr17Factory,
            'web_auth_login',
            15
        ) ?? $this->processCsrf($request, $this->handleLoginSubmit(...));
    }

    private function handleLoginSubmit(ServerRequestInterface $req): ResponseInterface
    {
        $hadChoice = \App\Core\Template\Application\Service\UserLoginTemplateSyncService::hasExplicitLoginChoice(
            $req,
            $this->session
        );
        $response = $this->authController->loginSubmit($req);
        if ($response->getStatusCode() === 302) {
            $response = $this->syncAuthenticatedUserSession($req, $response, $hadChoice);
        }

        return $response;
    }

    private function syncAuthenticatedUserSession(
        ServerRequestInterface $req,
        ResponseInterface $response,
        bool $hadExplicitTheme
    ): ResponseInterface {
        $userId = (int) ($this->currentUser->getId() ?? ($this->session->get('user_id') ?? 0));
        $userData = $userId > 0 ? $this->userRepository->findById($userId) : null;
        if ($userData === null) {
            return $response;
        }

        $sessionLocale = (string) ($this->session->get('app_locale') ?? '');
        $effectiveLocale = preg_match('/^[a-z]{2}$/', $sessionLocale) === 1
            ? $sessionLocale
            : $userData->getLocale();
        if ($effectiveLocale !== $userData->getLocale()) {
            $this->userRepository->updateLocale((int) $userData->getId(), $effectiveLocale);
        }

        $existingUser = is_array($this->session->get('user')) ? $this->session->get('user') : [];
        $userPayload = array_merge($existingUser, [
            'id'           => $userData->getId(),
            'username'     => $userData->getUsername(),
            'email'        => $userData->getEmail(),
            'is_superuser' => $userData->isSuperuser(),
            'is_active'    => $userData->isActive(),
        ]);
        $this->session->set('user', $userPayload);
        $this->session->set('user_id', $userData->getId());
        $this->session->set('app_locale', $effectiveLocale);
        $this->currentUser->login(new Identity((int) $userData->getId(), $effectiveLocale));

        return \App\Core\Template\Application\Service\UserLoginTemplateSyncService::synchronizeOnLogin(
            $this->shellResolver,
            (int) $userData->getId(),
            $req,
            $this->session,
            $hadExplicitTheme,
            $response
        ) ?? $response;
    }

    private function dispatchForgotPasswordRoute(ServerRequestInterface $request): ResponseInterface
    {
        return $this->dispatchRateLimitedAuthStep(
            $request,
            'web_auth_forgot',
            $this->authController->forgotPasswordForm(...),
            $this->authController->forgotPasswordSubmit(...)
        );
    }

    private function dispatchResetPasswordRoute(ServerRequestInterface $request): ResponseInterface
    {
        return $this->dispatchRateLimitedAuthStep(
            $request,
            'web_auth_reset',
            $this->authController->resetPasswordForm(...),
            $this->authController->resetPasswordSubmit(...)
        );
    }

    private function dispatchMfaVerifyRoute(ServerRequestInterface $request): ResponseInterface
    {
        return $this->dispatchRateLimitedAuthStep(
            $request,
            'web_auth_mfa',
            $this->authController->mfaVerifyForm(...),
            $this->authController->mfaVerifySubmit(...)
        );
    }

    /**
     * @param callable(ServerRequestInterface): ResponseInterface $getHandler
     * @param callable(ServerRequestInterface): ResponseInterface $postHandler
     */
    private function dispatchRateLimitedAuthStep(
        ServerRequestInterface $request,
        string $scope,
        callable $getHandler,
        callable $postHandler
    ): ResponseInterface {
        if ($request->getMethod() !== 'POST') {
            return $getHandler($request);
        }

        return \App\Core\Security\Http\WebRouteRateLimiter::checkOrReject(
            $request,
            $this->psr17Factory,
            $scope,
            10
        ) ?? $this->processCsrf($request, $postHandler);
    }
}
