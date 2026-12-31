<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Csrf\StatelessGuestCsrfCookieService;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Http\HttpCookieBuilder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Session\SessionInterface;

/**
 * RFC 6265bis & OWASP ASVS 5.0 Host-Only Session Middleware.
 *
 * Replaces `Yiisoft\Session\SessionMiddleware` (which unconditionally appends `Domain=<host>` and breaks
 * `__Host-*` session cookies in all modern browsers) by delegating all `Set-Cookie` formatting to
 * `HttpCookieBuilder::build()` with zero `Domain` attribute, trusted-proxy HTTPS awareness, and
 * stateless pre-session guest CSRF cookie synchronization.
 */
final readonly class HostOnlySessionMiddleware implements MiddlewareInterface
{
    public function __construct(
        private SessionInterface $session,
        private ?StatelessGuestCsrfCookieService $guestCsrfCookies = null,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $requestSessionId = $this->getSessionIdFromRequest($request);
        if ($requestSessionId !== null && $this->session->getId() === null) {
            $this->session->setId($requestSessionId);
        }
        $this->guestCsrfCookies?->beginRequest($request);

        $completed = false;
        try {
            $response = $handler->handle($request);
            $completed = true;

            return $this->commitSession($request, $response);
        } finally {
            if (!$completed) {
                $this->session->discard();
            }
            $this->guestCsrfCookies?->endRequest();
        }
    }

    private function commitSession(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $wasActive = $this->session->isActive();
        $sessionPayload = $wasActive ? $this->session->all() : [];
        $hasStatefulPayload = $wasActive && $sessionPayload !== [];
        $hasAuthenticatedActor = $wasActive && (
            (int) ($sessionPayload['user_id'] ?? 0) > 0
            || is_array($sessionPayload['user'] ?? null)
            || (int) ($sessionPayload['cms_customer_id'] ?? 0) > 0
            || (int) ($sessionPayload['portal_actor_id'] ?? 0) > 0
        );

        if ($wasActive) {
            $this->session->close();
        }

        if ($this->guestCsrfCookies !== null) {
            $response = $this->guestCsrfCookies->finalizeResponse($request, $response, $hasAuthenticatedActor);
        }

        $requestSessionId = $this->getSessionIdFromRequest($request);
        $currentSessionId = $this->session->getId();
        if ($this->guestCsrfCookies !== null && $wasActive && !$hasStatefulPayload) {
            return $requestSessionId !== null && $currentSessionId !== $requestSessionId
                ? $this->appendExpiredSessionCookie($request, $response)
                : $response;
        }

        if ($currentSessionId === null || $currentSessionId === '' || $requestSessionId === $currentSessionId) {
            return $response;
        }

        [$isSecure, $lifetime, $path, $sameSite, $httpOnly] = $this->resolveCookieAttributes($request);

        return $response->withAddedHeader(
            'Set-Cookie',
            HttpCookieBuilder::build(
                name: $this->session->getName(),
                value: $currentSessionId,
                secure: $isSecure,
                maxAge: $lifetime,
                path: $path,
                sameSite: $sameSite,
                httpOnly: $httpOnly,
            )
        );
    }

    private function appendExpiredSessionCookie(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        [$isSecure, , $path, $sameSite, $httpOnly] = $this->resolveCookieAttributes($request);

        return $response->withAddedHeader(
            'Set-Cookie',
            HttpCookieBuilder::expire(
                name: $this->session->getName(),
                secure: $isSecure,
                path: $path,
                sameSite: $sameSite,
                httpOnly: $httpOnly,
            )
        );
    }

    /** @return array{0: bool, 1: int, 2: string, 3: string, 4: bool} */
    private function resolveCookieAttributes(ServerRequestInterface $request): array
    {
        $params = $this->session->getCookieParameters();
        $isSecure = !empty($params['secure']) || ClientIpResolver::isHttps($request);
        $lifetime = max(0, (int) ($params['lifetime'] ?? 0));
        $path = is_string($params['path'] ?? null) && $params['path'] !== '' ? $params['path'] : '/';
        $sameSite = is_string($params['samesite'] ?? null) && $params['samesite'] !== ''
            ? $params['samesite']
            : 'Lax';
        $httpOnly = ($params['httponly'] ?? true) !== false;

        return [$isSecure, $lifetime, $path, $sameSite, $httpOnly];
    }

    private function getSessionIdFromRequest(ServerRequestInterface $request): ?string
    {
        $cookies = $request->getCookieParams();
        $sid = $cookies[$this->session->getName()] ?? null;

        return is_string($sid) && $sid !== '' ? $sid : null;
    }
}
