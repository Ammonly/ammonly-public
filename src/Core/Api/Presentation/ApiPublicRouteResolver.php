<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Api\Domain\Model\ResolvedApiRouteContext;
use App\Core\Api\Presentation\Controller\GuestPreAuthPreferencesApiController;
use App\Core\Asr\Presentation\Api\TinyAsrPackAndSyncApiController;
use App\Core\Security\Middleware\CsrfMiddleware;
use App\Core\Security\Middleware\RateLimiterMiddleware;
use App\Core\Tier\Presentation\Api\ClusterNodeHandshakeApiController;
use App\Modules\Workspace\Start\Users\Presentation\Api\AuthApiController;
use App\Modules\Workspace\Start\Users\Presentation\Api\LocaleApiController;
use App\Modules\Workspace\Start\Users\Presentation\Api\SsoPublicApiController;
use App\Modules\Workspace\Start\Users\Presentation\Api\WebAuthnApiController;
use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Resolves and routes public, unauthenticated API v1 endpoints with dedicated rate limiters and CSRF.
 *
 * @package App\Core\Api\Presentation
 */
final readonly class ApiPublicRouteResolver
{
    private const string API_V1_PREFIX = '/api/v1/';

    public function __construct(
        private AuthApiController $authApi,
        private LocaleApiController $localeApi,
        private RateLimiterMiddleware $loginLimiter,
        private CsrfMiddleware $csrf,
        private ?SsoPublicApiController $ssoPublicApi = null,
        private ?WebAuthnApiController $webAuthnApi = null,
        private ?ClusterNodeHandshakeApiController $clusterNodeApi = null,
        private ?GuestPreAuthPreferencesApiController $guestUiApi = null,
        private ?TinyAsrPackAndSyncApiController $tinyAsrPackApi = null,
    ) {
    }

    /**
     * Routes Guest-plane public/unauthenticated endpoints (`0` public routes on User and System planes!).
     */
    public function routePublicEndpoint(string $path, ServerRequestInterface $req): ?ResponseInterface
    {
        $resolved = $req->getAttribute(ResolvedApiRouteContext::ATTRIBUTE_NAME);
        if ($resolved instanceof ResolvedApiRouteContext && $resolved->plane !== ApiPlane::Guest) {
            return null;
        }

        $effectivePath = ($resolved instanceof ResolvedApiRouteContext)
            ? $resolved->normalizedHandlerPath
            : $this->normalizeApiPath($path);

        $authHandler = $this->resolveAuthPublicHandler($effectivePath, $req);
        if ($authHandler !== null) {
            return $this->loginLimiter->process($req, $authHandler);
        }

        return $this->routeNonAuthEndpoint($effectivePath, $req);
    }

    private function routeNonAuthEndpoint(string $normPath, ServerRequestInterface $req): ?ResponseInterface
    {
        $method = strtoupper($req->getMethod());
        if ($normPath === self::API_V1_PREFIX . 'user/locale' && $method === 'POST') {
            return $this->csrf->process($req, $this->closureHandler(
                fn(ServerRequestInterface $r): ResponseInterface => $this->localeApi->setLocale($r)
            ));
        }
        $asrResponse = $this->tryRouteTinyAsrPack($normPath, $method, $req);
        if ($asrResponse !== null || $this->guestUiApi === null) {
            return $asrResponse;
        }

        $uiApi = $this->guestUiApi;

        return match ([$normPath, $method]) {
            [self::API_V1_PREFIX . 'guest/health', 'GET'] => $uiApi->health(),
            [self::API_V1_PREFIX . 'guest/ui/bootstrap', 'GET'] => $this->loginLimiter->process(
                $req,
                $this->closureHandler(static fn(ServerRequestInterface $r): ResponseInterface => $uiApi->bootstrap($r))
            ),
            [self::API_V1_PREFIX . 'guest/ui/preferences', 'POST'] => $this->loginLimiter->process(
                $req,
                $this->closureHandler(fn(ServerRequestInterface $r): ResponseInterface => $this->csrf->process(
                    $r,
                    $this->closureHandler(
                        static fn(ServerRequestInterface $in): ResponseInterface => $uiApi->updatePreferences($in)
                    )
                ))
            ),
            default => null,
        };
    }

    private function tryRouteTinyAsrPack(
        string $normPath,
        string $method,
        ServerRequestInterface $req,
    ): ?ResponseInterface {
        $asrMatch = [];
        if (
            $this->tinyAsrPackApi === null
            || $method !== 'GET'
            || preg_match('#^/api/v1/guest/asr/packs/([a-zA-Z0-9._-]+)$#', $normPath, $asrMatch) !== 1
        ) {
            return null;
        }
        $packApi = $this->tinyAsrPackApi;
        $file = $asrMatch[1];

        return $this->loginLimiter->process(
            $req,
            $this->closureHandler(
                static fn(ServerRequestInterface $r): ResponseInterface => $packApi->serveRuntimePack($r, $file)
            )
        );
    }

    /**
     * Resolves authentication, WebAuthn assertion, or SSO ceremony public handler.
     */
    public function resolveAuthPublicHandler(string $path, ServerRequestInterface $req): ?RequestHandlerInterface
    {
        $method = strtoupper($req->getMethod());
        $coreAction = match ($path) {
            self::API_V1_PREFIX . 'auth/login'           => 'login',
            self::API_V1_PREFIX . 'auth/mfa-verify'      => $method === 'POST' ? 'mfaVerify' : null,
            self::API_V1_PREFIX . 'auth/forgot-password' => $method === 'POST' ? 'forgotPassword' : null,
            self::API_V1_PREFIX . 'auth/reset-password'  => $method === 'POST' ? 'resetPassword' : null,
            default                                      => null,
        };

        if ($coreAction !== null) {
            return $this->closureHandler(fn(ServerRequestInterface $r): ResponseInterface => match ($coreAction) {
                'login'          => $this->authApi->login($r),
                'mfaVerify'      => $this->authApi->mfaVerify($r),
                'forgotPassword' => $this->authApi->forgotPassword($r),
                'resetPassword'  => $this->authApi->resetPassword($r),
            });
        }

        return $this->resolveWebAuthnHandler($path, $method)
            ?? $this->resolveSsoPublicHandler($path, $method)
            ?? $this->resolveClusterHandshakeHandler($path, $method);
    }

    private function resolveClusterHandshakeHandler(string $path, string $method): ?RequestHandlerInterface
    {
        $handshakePath = self::API_V1_PREFIX . 'cluster/handshake';
        if ($this->clusterNodeApi === null || $method !== 'POST' || $path !== $handshakePath) {
            return null;
        }
        $api = $this->clusterNodeApi;

        return $this->closureHandler(static fn(ServerRequestInterface $r): ResponseInterface => $api->handshake($r));
    }

    private function resolveWebAuthnHandler(string $path, string $method): ?RequestHandlerInterface
    {
        if ($this->webAuthnApi === null || $method !== 'POST') {
            return null;
        }
        $api = $this->webAuthnApi;

        return match ($path) {
            self::API_V1_PREFIX . 'auth/webauthn/options' => $this->closureHandler(
                static fn(ServerRequestInterface $r): ResponseInterface => $api->authOptions($r)
            ),
            self::API_V1_PREFIX . 'auth/webauthn/verify' => $this->closureHandler(
                static fn(ServerRequestInterface $r): ResponseInterface => $api->authVerify($r)
            ),
            default => null,
        };
    }

    private function resolveSsoPublicHandler(string $path, string $method): ?RequestHandlerInterface
    {
        if ($this->ssoPublicApi === null) {
            return null;
        }
        $api = $this->ssoPublicApi;

        if ($path === self::API_V1_PREFIX . 'auth/sso/providers' && $method === 'GET') {
            return $this->closureHandler(static fn(): ResponseInterface => $api->listProviders());
        }

        return $this->matchSsoActionHandler($api, $path, $method);
    }

    private function matchSsoActionHandler(
        SsoPublicApiController $api,
        string $path,
        string $method
    ): ?RequestHandlerInterface {
        $pattern = '#^/api/v1/auth/sso/([a-z0-9][a-z0-9\-_]{1,62})/'
            . '(initiate|exchange|acs|metadata\.xml|backchannel-logout|slo)$#';
        if (preg_match($pattern, $path, $m) !== 1) {
            return null;
        }

        $slug = $m[1];
        $action = $m[2];

        return match (true) {
            $action === 'initiate' && $method === 'POST' => $this->closureHandler(
                static fn(ServerRequestInterface $r): ResponseInterface => $api->initiate($r, $slug)
            ),
            $action === 'exchange' && $method === 'POST' => $this->closureHandler(
                static fn(ServerRequestInterface $r): ResponseInterface => $api->exchangeOidc($r, $slug)
            ),
            $action === 'acs' && $method === 'POST' => $this->closureHandler(
                static fn(ServerRequestInterface $r): ResponseInterface => $api->consumeSamlAcs($r, $slug)
            ),
            $action === 'metadata.xml' && $method === 'GET' => $this->closureHandler(
                static fn(ServerRequestInterface $r): ResponseInterface => $api->metadataXml($r, $slug)
            ),
            $action === 'backchannel-logout' && $method === 'POST' => $this->closureHandler(
                static fn(ServerRequestInterface $r): ResponseInterface => $api->backChannelLogout($r, $slug)
            ),
            $action === 'slo' && in_array($method, ['GET', 'POST'], true) => $this->closureHandler(
                static fn(ServerRequestInterface $r): ResponseInterface => $api->singleLogout($r, $slug)
            ),
            default => null,
        };
    }

    /**
     * Normalizes versioned API sub-namespace prefixes to standard /api/v1 routes.
     */
    public function normalizeApiPath(string $path): string
    {
        $subNamespaces = array_map(
            static fn(string $n): string => $n . '/',
            \App\Core\Tier\Domain\Service\TierRegistry::names()
        );

        foreach ($subNamespaces as $sub) {
            $prefix = self::API_V1_PREFIX . $sub;
            if (str_starts_with($path, $prefix)) {
                $path = self::API_V1_PREFIX . substr($path, strlen($prefix));
                break;
            }
        }

        if (str_starts_with($path, self::API_V1_PREFIX . 'guest/auth/')) {
            $rest = substr($path, strlen(self::API_V1_PREFIX . 'guest/'));
            return match ($rest) {
                'auth/password-reset/request' => self::API_V1_PREFIX . 'auth/forgot-password',
                'auth/password-reset/confirm' => self::API_V1_PREFIX . 'auth/reset-password',
                default                       => self::API_V1_PREFIX . $rest,
            };
        }

        return $path;
    }

    /**
     * @param Closure(ServerRequestInterface): ResponseInterface $fn
     */
    private function closureHandler(Closure $fn): RequestHandlerInterface
    {
        return new class($fn) implements RequestHandlerInterface {
            public function __construct(private Closure $fn)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->fn)($request);
            }
        };
    }
}
