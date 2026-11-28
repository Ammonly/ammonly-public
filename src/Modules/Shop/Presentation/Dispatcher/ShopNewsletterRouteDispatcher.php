<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\WebRouteRateLimiter;
use App\Modules\Shop\Newsletter\Presentation\Web\ShopNewsletterWebController;
use Closure;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Sub-dispatcher routing Storefront Newsletter endpoints (`/newsletter/*` & legacy `/subscriptions/subscribe`)
 * with CSRF protection + rate limiting on browser forms and stateless HMAC verification on RFC 8058 One-Click.
 *
 * @package App\Modules\Shop\Presentation\Dispatcher
 */
final readonly class ShopNewsletterRouteDispatcher
{
    private const int WRITE_RATE_LIMIT = 15;
    private const int WRITE_WINDOW_SECONDS = 60;

    public function __construct(
        private ?ShopNewsletterWebController $controller = null,
        private ?ResponseFactoryInterface $responseFactory = null,
        private ?MiddlewareInterface $csrfMiddleware = null
    ) {
    }

    private const string ROUTE_SUBSCRIPTIONS_SUBSCRIBE = '/subscriptions/subscribe';

    private const array POST_ONLY_ROUTES = [
        '/newsletter/subscribe',
        self::ROUTE_SUBSCRIPTIONS_SUBSCRIBE,
        '/newsletter/one-click-unsubscribe',
    ];

    public function dispatch(string $norm, string $method, ServerRequestInterface $request): ?ResponseInterface
    {
        $ctrl = $this->controller;
        $isNewsletterRoute = str_starts_with($norm, '/newsletter/') || $norm === self::ROUTE_SUBSCRIPTIONS_SUBSCRIBE;
        if ($ctrl === null || !$isNewsletterRoute) {
            return null;
        }

        if ($method !== 'POST' && in_array($norm, self::POST_ONLY_ROUTES, true)) {
            return $this->responseFactory?->createResponse(405)->withHeader('Allow', 'POST');
        }

        return match ($method) {
            'GET', 'HEAD' => $this->dispatchGet($ctrl, $norm, $request),
            'POST'        => $this->dispatchPost($ctrl, $norm, $request),
            default       => null,
        };
    }

    private function dispatchGet(
        ShopNewsletterWebController $ctrl,
        string $norm,
        ServerRequestInterface $request
    ): ?ResponseInterface {
        return match ($norm) {
            '/newsletter/confirm'             => $ctrl->confirmPage($request),
            '/newsletter/unsubscribe'         => $ctrl->unsubscribePage($request),
            '/newsletter/unsubscribe/confirm' => $ctrl->unsubscribeConfirmPage($request),
            default                           => null,
        };
    }

    private function dispatchPost(
        ShopNewsletterWebController $ctrl,
        string $norm,
        ServerRequestInterface $request
    ): ?ResponseInterface {
        if ($norm === '/newsletter/one-click-unsubscribe') {
            return $this->guardRateLimitOnly(
                $request,
                'shop_newsletter_one_click',
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->oneClickUnsubscribe($r)
            );
        }

        return match ($norm) {
            '/newsletter/subscribe', self::ROUTE_SUBSCRIPTIONS_SUBSCRIBE => $this->guardCsrfMutation(
                $request,
                'shop_newsletter_subscribe',
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->subscribe($r)
            ),
            '/newsletter/confirm' => $this->guardCsrfMutation(
                $request,
                'shop_newsletter_confirm',
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->confirmSubmit($r)
            ),
            '/newsletter/unsubscribe' => $this->guardCsrfMutation(
                $request,
                'shop_newsletter_unsubscribe',
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->unsubscribeSubmit($r)
            ),
            '/newsletter/unsubscribe/confirm' => $this->guardCsrfMutation(
                $request,
                'shop_newsletter_unsubscribe_confirm',
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->unsubscribeConfirmSubmit($r)
            ),
            default => null,
        };
    }

    private function guardRateLimitOnly(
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

        return $action($request);
    }

    private function guardCsrfMutation(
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
