<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Customer\Presentation\Web\CmsCustomerAccountWebController;
use App\Modules\Cms\Ecommerce\Customer\Presentation\Web\CmsCustomerAftersalesWebController;
use App\Modules\Cms\Ecommerce\Customer\Presentation\Web\CmsCustomerAuthWebController;
use App\Modules\Cms\Ecommerce\Customer\Presentation\Web\CmsCustomerInquiriesWebController;
use App\Modules\Cms\Ecommerce\Customer\Presentation\Web\CmsCustomerEmailVerificationWebController;
use App\Modules\Cms\Ecommerce\Customer\Presentation\Web\CmsCustomerPasswordResetWebController;
use App\Modules\Cms\Ecommerce\Customer\Presentation\Web\CmsCustomerTicketsWebController;
use App\Modules\Cms\Start\Settings\Presentation\Web\CmsCustomerPrivacyWebController;
use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Route dispatcher dedicated to customer account, authentication, and aftersales funnels.
 *
 * @package App\Modules\Cms\Start\Settings\Presentation\Dispatcher
 */
final readonly class CmsCustomerRouteDispatcher
{
    public function __construct(
        private ?CmsCustomerAuthWebController $authWebController = null,
        private ?CmsCustomerAccountWebController $accountWebController = null,
        private ?CmsCustomerAftersalesWebController $aftersalesWebController = null,
        private ?MiddlewareInterface $csrfMiddleware = null,
        private ?CmsCustomerPrivacyWebController $privacyWebController = null,
        private ?CmsCustomerPasswordResetWebController $passwordResetWebController = null,
        private ?CmsCustomerInquiriesWebController $inquiriesWebController = null,
        private ?CmsCustomerTicketsWebController $ticketsWebController = null,
        private ?CmsCustomerEmailVerificationWebController $emailVerificationWebController = null
    ) {
    }

    /**
     * Dispatches request to customer authentication, account, or aftersales web controllers.
     */
    public function dispatch(
        string $norm,
        string $method,
        ServerRequestInterface $request
    ): ?ResponseInterface {
        return $this->dispatchAuth($norm, $method, $request)
            ?? $this->dispatchPasswordReset($norm, $method, $request)
            ?? $this->dispatchEmailVerification($norm, $method, $request)
            ?? $this->dispatchAccount($norm, $method, $request)
            ?? $this->dispatchTickets($norm, $method, $request)
            ?? $this->dispatchInquiries($norm, $method, $request)
            ?? $this->dispatchPrivacy($norm, $method, $request)
            ?? $this->dispatchAftersales($norm, $method, $request);
    }

    private function dispatchTickets(
        string $norm,
        string $method,
        ServerRequestInterface $request
    ): ?ResponseInterface {
        $ctrl = $this->ticketsWebController;
        if ($ctrl === null || !str_starts_with($norm, '/account/tickets')) {
            return null;
        }
        $response = null;
        if ($norm === '/account/tickets' || $norm === '/account/tickets/') {
            $response = $ctrl->ticketsList($request);
        } elseif ($norm === '/account/tickets/create') {
            $response = $method === 'POST'
                ? $this->withRateLimitedCsrf(
                    $request,
                    'shop_customer_ticket_create',
                    15,
                    static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->submitTicket($r)
                )
                : $ctrl->createForm($request);
        } elseif (preg_match('#^/account/tickets/(\d+)$#', $norm, $m) === 1) {
            $response = $ctrl->ticketDetail($request, (int) $m[1]);
        } elseif (preg_match('#^/account/tickets/(\d+)/reply$#', $norm, $m) === 1) {
            $id = (int) $m[1];
            $response = $method !== 'POST'
                ? (new \Nyholm\Psr7\Factory\Psr17Factory())->createResponse(405)->withHeader('Allow', 'POST')
                : $this->withRateLimitedCsrf(
                    $request,
                    'shop_customer_ticket_reply',
                    30,
                    static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->replyTicket($r, $id)
                );
        }

        return $response;
    }

    private function dispatchInquiries(
        string $norm,
        string $method,
        ServerRequestInterface $request
    ): ?ResponseInterface {
        $ctrl = $this->inquiriesWebController;
        if ($ctrl === null || !str_starts_with($norm, '/account/inquiries')) {
            return null;
        }

        $response = null;
        if ($norm === '/account/inquiries' || $norm === '/account/inquiries/') {
            $response = $ctrl->inquiriesList($request);
        } elseif (preg_match('#^/account/inquiries/(\d+)$#', $norm, $m)) {
            $response = $ctrl->inquiryDetail($request, (int) $m[1]);
        } elseif (preg_match('#^/account/inquiries/(\d+)/reply$#', $norm, $m)) {
            $id = (int) $m[1];
            $response = $method !== 'POST'
                ? (new \Nyholm\Psr7\Factory\Psr17Factory())->createResponse(405)->withHeader('Allow', 'POST')
                : $this->withRateLimitedCsrf(
                    $request,
                    'shop_customer_inquiry_reply',
                    30,
                    static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->reply($r, $id)
                );
        }

        return $response;
    }

    private function dispatchPasswordReset(
        string $norm,
        string $method,
        ServerRequestInterface $request
    ): ?ResponseInterface {
        $ctrl = $this->passwordResetWebController;
        if ($ctrl === null) {
            return null;
        }

        return match ($norm) {
            '/forgot-password' => $method === 'POST'
                ? $this->withRateLimitedCsrf(
                    $request,
                    'shop_web_forgot_password',
                    8,
                    static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->forgotPasswordSubmit($r)
                )
                : $ctrl->forgotPasswordForm($request),
            '/reset-password'  => $method === 'POST'
                ? $this->withRateLimitedCsrf(
                    $request,
                    'shop_web_reset_password',
                    10,
                    static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->resetPasswordSubmit($r)
                )
                : $ctrl->resetPasswordForm($request),
            default            => null,
        };
    }

    /**
     * `GET /verify-email` only renders the confirmation form; every state change is a rate-limited CSRF `POST`.
     */
    private function dispatchEmailVerification(
        string $norm,
        string $method,
        ServerRequestInterface $request
    ): ?ResponseInterface {
        $ctrl = $this->emailVerificationWebController;
        $isConfirm = $norm === '/verify-email';
        if ($ctrl === null || (!$isConfirm && $norm !== '/account/verify-email/resend')) {
            return null;
        }
        if ($method !== 'POST') {
            return $isConfirm
                ? $ctrl->confirmForm($request)
                : (new \Nyholm\Psr7\Factory\Psr17Factory())->createResponse(405)->withHeader('Allow', 'POST');
        }

        return $isConfirm
            ? $this->withRateLimitedCsrf(
                $request,
                'shop_web_verify_email',
                10,
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->confirmSubmit($r)
            )
            : $this->withRateLimitedCsrf(
                $request,
                'shop_web_verify_email_resend',
                5,
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->resend($r)
            );
    }

    private function dispatchAuth(
        string $norm,
        string $method,
        ServerRequestInterface $request
    ): ?ResponseInterface {
        if ($this->authWebController === null) {
            return null;
        }

        $ctrl = $this->authWebController;

        return match ($norm) {
            '/login'     => $method === 'POST'
                ? $this->withRateLimitedCsrf($request, 'shop_web_login', 15, static fn($r) => $ctrl->login($r))
                : $ctrl->loginForm($request),
            '/login/mfa' => $method === 'POST'
                ? $this->withRateLimitedCsrf(
                    $request,
                    'shop_web_mfa',
                    10,
                    static fn($r) => $ctrl->mfaVerifySubmit($r)
                )
                : $ctrl->mfaVerifyForm($request),
            '/register'  => $method === 'POST'
                ? $this->withRateLimitedCsrf($request, 'shop_web_register', 10, static fn($r) => $ctrl->register($r))
                : $ctrl->registerForm($request),
            '/logout'   => $method === 'POST'
                ? $this->withCsrf($request, static fn(ServerRequestInterface $r) => $ctrl->logout($r))
                : (new \Nyholm\Psr7\Factory\Psr17Factory())->createResponse(405)->withHeader('Allow', 'POST'),
            default     => null,
        };
    }

    /**
     * @param Closure(ServerRequestInterface): ResponseInterface $action
     */
    private function withRateLimitedCsrf(
        ServerRequestInterface $request,
        string $scope,
        int $limit,
        Closure $action
    ): ResponseInterface {
        $throttled = \App\Core\Security\Http\WebRouteRateLimiter::checkOrReject(
            $request,
            new \Nyholm\Psr7\Factory\Psr17Factory(),
            $scope,
            $limit
        );

        return $throttled ?? $this->withCsrf($request, $action);
    }

    private function dispatchAccount(
        string $norm,
        string $method,
        ServerRequestInterface $request
    ): ?ResponseInterface {
        if ($this->accountWebController === null) {
            return null;
        }

        $ctrl = $this->accountWebController;

        if (preg_match('#^/account/orders/(\d+)(/pdf)?$#', $norm, $m)) {
            $orderId = (int) $m[1];
            return isset($m[2])
                ? $ctrl->downloadPdf($request, $orderId)
                : $ctrl->orderDetail($request, $orderId);
        }

        return match ($norm) {
            '/account', '/account/' => $ctrl->dashboard($request),
            '/account/orders'       => $ctrl->orders($request),
            '/account/profile'      => $method === 'POST'
                ? $this->withCsrf($request, static fn(ServerRequestInterface $r) => $ctrl->profileSubmit($r))
                : $ctrl->profile($request),
            default                 => null,
        };
    }

    private function dispatchPrivacy(
        string $norm,
        string $method,
        ServerRequestInterface $request
    ): ?ResponseInterface {
        $ctrl = $this->privacyWebController;
        if ($ctrl === null || !str_starts_with($norm, '/account/privacy')) {
            return null;
        }
        if ($method === 'GET' || $method === 'HEAD') {
            return match ($norm) {
                '/account/privacy'       => $ctrl->page($request),
                '/account/privacy/modal' => $ctrl->modal($request),
                default                  => null,
            };
        }
        return $method === 'POST' ? $this->dispatchPrivacyPost($ctrl, $norm, $request) : null;
    }

    private function dispatchPrivacyPost(
        CmsCustomerPrivacyWebController $ctrl,
        string $norm,
        ServerRequestInterface $request
    ): ?ResponseInterface {
        return match ($norm) {
            '/account/privacy/consent' => $this->withRateLimitedCsrf(
                $request,
                'shop_customer_privacy_consent',
                30,
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->consent($r)
            ),
            '/account/privacy/preferences' => $this->withRateLimitedCsrf(
                $request,
                'shop_customer_privacy_preferences',
                30,
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->preferences($r)
            ),
            '/account/privacy/clear' => $this->withRateLimitedCsrf(
                $request,
                'shop_customer_privacy_clear',
                30,
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->clear($r)
            ),
            '/account/privacy/newsletter' => $this->withRateLimitedCsrf(
                $request,
                'shop_customer_privacy_newsletter',
                20,
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->newsletter($r)
            ),
            default => null,
        };
    }

    private function dispatchAftersales(
        string $norm,
        string $method,
        ServerRequestInterface $request
    ): ?ResponseInterface {
        $ctrl = $this->aftersalesWebController;
        if ($ctrl === null) {
            return null;
        }

        if (preg_match('#^/account/orders/(\d+)/complaint$#', $norm, $m) === 1) {
            $orderId = (int) $m[1];
            return $method === 'POST'
                ? $this->withCsrf(
                    $request,
                    static fn(ServerRequestInterface $r) => $ctrl->submitComplaint($r, $orderId)
                )
                : $ctrl->complaintForm($request, $orderId);
        }

        return $norm === '/account/complaints' ? $ctrl->complaintsList($request) : null;
    }

    /**
     * @param Closure(ServerRequestInterface): ResponseInterface $action
     */
    private function withCsrf(ServerRequestInterface $request, Closure $action): ResponseInterface
    {
        $handler = new class($action) implements RequestHandlerInterface {
            public function __construct(private readonly Closure $act)
            {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return ($this->act)($req);
            }
        };

        if ($this->csrfMiddleware !== null) {
            return $this->csrfMiddleware->process($request, $handler);
        }

        return $handler->handle($request);
    }
}
