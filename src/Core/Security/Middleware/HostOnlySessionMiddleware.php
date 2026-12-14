<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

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
 * `HttpCookieBuilder::build()` with zero `Domain` attribute and trusted-proxy HTTPS awareness.
 */
final readonly class HostOnlySessionMiddleware implements MiddlewareInterface
{
    public function __construct(
        private SessionInterface $session,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $requestSessionId = $this->getSessionIdFromRequest($request);
        if ($requestSessionId !== null && $this->session->getId() === null) {
            $this->session->setId($requestSessionId);
        }

        $completed = false;
        try {
            $response = $handler->handle($request);
            $completed = true;
        } finally {
            if (!$completed) {
                $this->session->discard();
            }
        }

        return $this->commitSession($request, $response);
    }

    private function commitSession(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if ($this->session->isActive()) {
            $this->session->close();
        }

        $currentSessionId = $this->session->getId();
        if (
            $currentSessionId === null
            || $currentSessionId === ''
            || $this->getSessionIdFromRequest($request) === $currentSessionId
        ) {
            return $response;
        }

        $params = $this->session->getCookieParameters();
        $isSecure = !empty($params['secure']) || ClientIpResolver::isHttps($request);
        $lifetime = max(0, (int) ($params['lifetime'] ?? 0));
        $path = is_string($params['path'] ?? null) && $params['path'] !== '' ? $params['path'] : '/';
        $sameSite = is_string($params['samesite'] ?? null) && $params['samesite'] !== ''
            ? $params['samesite']
            : 'Strict';
        $httpOnly = ($params['httponly'] ?? true) !== false;

        $headerValue = HttpCookieBuilder::build(
            name: $this->session->getName(),
            value: $currentSessionId,
            secure: $isSecure,
            maxAge: $lifetime,
            path: $path,
            sameSite: $sameSite,
            httpOnly: $httpOnly,
        );

        return $response->withAddedHeader('Set-Cookie', $headerValue);
    }

    private function getSessionIdFromRequest(ServerRequestInterface $request): ?string
    {
        $cookies = $request->getCookieParams();
        $sid = $cookies[$this->session->getName()] ?? null;

        return is_string($sid) && $sid !== '' ? $sid : null;
    }
}
