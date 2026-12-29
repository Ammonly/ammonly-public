<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\WebRouteRateLimiter;
use App\Modules\Cms\Start\Settings\Presentation\Web\CmsGuestPrivacyWebController;
use Closure;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Sub-dispatcher routing isolated Guest (`/guest/privacy*`) storefront privacy endpoints
 * with mandatory CSRF protection and proxy-aware rate limiting on all state mutations.
 *
 * @package App\Modules\Cms\Start\Settings\Presentation\Dispatcher
 */
final readonly class CmsPrivacyRouteDispatcher
{
    private const int WRITE_RATE_LIMIT = 30;
    private const int WRITE_WINDOW_SECONDS = 60;

    public function __construct(
        private ?CmsGuestPrivacyWebController $guestPrivacyController = null,
        private ?ResponseFactoryInterface $responseFactory = null,
        private ?MiddlewareInterface $csrfMiddleware = null
    ) {
    }

    public function dispatch(string $norm, string $method, ServerRequestInterface $request): ?ResponseInterface
    {
        $ctrl = $this->guestPrivacyController;
        if ($ctrl === null || !str_starts_with($norm, '/guest/privacy')) {
            return null;
        }

        if ($method === 'GET' || $method === 'HEAD') {
            return match ($norm) {
                '/guest/privacy'       => $ctrl->page($request),
                '/guest/privacy/modal' => $ctrl->modal($request),
                default                => null,
            };
        }

        return $method === 'POST' ? $this->dispatchPost($ctrl, $norm, $request) : null;
    }

    private function dispatchPost(
        CmsGuestPrivacyWebController $ctrl,
        string $norm,
        ServerRequestInterface $request
    ): ?ResponseInterface {
        return match ($norm) {
            '/guest/privacy/consent' => $this->guardMutation(
                $request,
                'shop_guest_privacy_consent',
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->consent($r)
            ),
            '/guest/privacy/preferences' => $this->guardMutation(
                $request,
                'shop_guest_privacy_preferences',
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->preferences($r)
            ),
            '/guest/privacy/clear' => $this->guardMutation(
                $request,
                'shop_guest_privacy_clear',
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->clear($r)
            ),
            default => null,
        };
    }

    private function guardMutation(
        ServerRequestInterface $request,
        string $scope,
        Closure $action
    ): ResponseInterface {
        if ($this->responseFactory !== null) {
            $throttled = WebRouteRateLimiter::checkOrReject(
                $request,
                $this->responseFactory,
                $scope,
                self::WRITE_RATE_LIMIT,
                self::WRITE_WINDOW_SECONDS,
                true
            );
            if ($throttled !== null) {
                return $throttled;
            }
        }

        $handler = new class ($action) implements RequestHandlerInterface {
            public function __construct(private readonly Closure $act)
            {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return ($this->act)($req);
            }
        };

        return $this->csrfMiddleware !== null
            ? $this->csrfMiddleware->process($request, $handler)
            : $handler->handle($request);
    }
}
