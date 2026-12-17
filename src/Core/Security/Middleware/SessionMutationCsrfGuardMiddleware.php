<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Global PSR-15 guard enforcing `CsrfMiddleware` on every state-changing HTTP request executed
 * under active browser session authentication (`#135`, ADR-0022).
 */
final readonly class SessionMutationCsrfGuardMiddleware implements MiddlewareInterface
{
    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function __construct(
        private CsrfMiddleware $csrfMiddleware,
        private ?CurrentUser $currentUser = null,
        private ?SessionInterface $session = null,
    ) {
    }

    public static function fromContainer(ContainerInterface $container): ?self
    {
        if (!$container->has(CsrfMiddleware::class)) {
            return null;
        }
        $csrf = $container->get(CsrfMiddleware::class);
        if (!$csrf instanceof CsrfMiddleware) {
            return null;
        }
        $user = $container->has(CurrentUser::class) ? $container->get(CurrentUser::class) : null;
        $session = $container->has(SessionInterface::class) ? $container->get(SessionInterface::class) : null;

        return new self(
            $csrf,
            $user instanceof CurrentUser ? $user : null,
            $session instanceof SessionInterface ? $session : null
        );
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->requiresGlobalSessionCsrf($request)) {
            return $handler->handle($request);
        }

        return $this->csrfMiddleware->process($request, $handler);
    }

    private function requiresGlobalSessionCsrf(ServerRequestInterface $request): bool
    {
        $isUnsafeMethod = !in_array(strtoupper($request->getMethod()), self::SAFE_METHODS, true);
        if (!$isUnsafeMethod || $request->getAttribute('internal_subrequest') === true) {
            return false;
        }
        $isApiV1Path = str_starts_with($request->getUri()->getPath(), '/api/v1/');
        $hasStatelessAuth = $isApiV1Path && (
            str_starts_with(trim($request->getHeaderLine('Authorization')), 'Bearer ')
            || trim($request->getHeaderLine('X-API-Key')) !== ''
            || trim($request->getHeaderLine('X-Signature')) !== ''
        );

        return !$hasStatelessAuth && $this->hasAuthenticatedBrowserSession($request);
    }

    private function hasAuthenticatedBrowserSession(ServerRequestInterface $request): bool
    {
        $hasUserObject = $this->currentUser !== null
            && !$this->currentUser->isGuest()
            && $this->currentUser->getId() !== null;
        if ($hasUserObject || $request->getAttribute('user_id') !== null || is_array($request->getAttribute('user'))) {
            return true;
        }
        if ($this->session === null || !$this->session->isActive()) {
            return false;
        }

        return (int) $this->session->get('user_id', 0) > 0
            || is_array($this->session->get('user'))
            || (int) $this->session->get('shop_customer_id', 0) > 0;
    }
}
