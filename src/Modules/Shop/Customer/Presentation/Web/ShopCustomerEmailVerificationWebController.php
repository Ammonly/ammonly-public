<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Customer\Application\DTO\ShopCustomerEmailVerificationConfirmDto;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAccountService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerEmailVerificationService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerRegistrationMailerService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Presentation\Service\StorefrontWebContextHelper;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment;
use Yiisoft\Session\SessionInterface;

/**
 * Storefront Web controller for the `/shop/verify-email` e-mail ownership confirmation flow.
 *
 * `GET` only renders a confirmation form (mail scanners prefetch e-mailed links); the confirmation happens on
 * `POST` and only inside the session of the account the link was issued for.
 *
 * @package App\Modules\Shop\Customer\Presentation\Web
 */
final readonly class ShopCustomerEmailVerificationWebController
{
    public const string STATE_LOGIN_REQUIRED = 'login_required';
    public const string STATE_CONFIRM = 'confirm';
    public const string STATE_DONE = 'done';
    public const string STATE_INVALID = 'invalid';
    public const string STATE_RESENT = 'resent';
    public const string STATE_RESEND_WAIT = 'resend_wait';

    private const string VIEW = 'shop/account/verify_email.twig';
    private const string ROUTE_VERIFY = '/shop/verify-email';

    public function __construct(
        private ShopCustomerEmailVerificationService $verificationService,
        private ShopCustomerAccountService $customerService,
        private ShopCatalogService $catalogService,
        private ShopCartService $cartService,
        private Environment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ShopCustomerSessionManager $sessionManager = new ShopCustomerSessionManager(),
        private ?SessionInterface $session = null,
        private ?ShopCustomerRegistrationMailerService $registrationMailer = null,
        private RequestValidationService $validationService = new RequestValidationService()
    ) {
    }

    public function confirmForm(ServerRequestInterface $request): ResponseInterface
    {
        $token = trim((string) ($request->getQueryParams()['token'] ?? ''));

        return $this->renderState($request, $this->resolveState($request, $token), $token);
    }

    public function confirmSubmit(ServerRequestInterface $request): ResponseInterface
    {
        $validation = $this->validationService->validateRequest(
            $request,
            ShopCustomerEmailVerificationConfirmDto::class
        );
        $token = $validation->dto instanceof ShopCustomerEmailVerificationConfirmDto ? $validation->dto->token : '';
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
        if ($customerId === null) {
            return $this->renderState($request, self::STATE_LOGIN_REQUIRED, $token);
        }
        $confirmed = $validation->isValid && $this->verificationService->confirm($customerId, $token);
        if ($confirmed) {
            $this->customerService->confirmEmailOwnership($customerId, $this->session?->getId());
        }

        return $this->renderState(
            $request,
            $confirmed || !$this->verificationService->isPending($customerId) ? self::STATE_DONE : self::STATE_INVALID
        );
    }

    public function resend(ServerRequestInterface $request): ResponseInterface
    {
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
        $customer = $customerId !== null ? $this->customerService->getCustomer($customerId) : null;
        if ($customer === null) {
            return $this->renderState($request, self::STATE_LOGIN_REQUIRED);
        }
        if ($customer->emailVerified) {
            return $this->renderState($request, self::STATE_DONE);
        }
        $sent = $this->registrationMailer?->sendEmailVerification(
            $customer,
            StorefrontWebContextHelper::resolveShopLocale($request),
            ClientIpResolver::fromEnvironment()->resolveHost($request)
        ) ?? false;

        return $this->renderState($request, $sent ? self::STATE_RESENT : self::STATE_RESEND_WAIT);
    }

    private function resolveState(ServerRequestInterface $request, string $token): string
    {
        $customerId = $this->sessionManager->getAuthenticatedCustomerId($request, $this->session);
        if ($customerId === null) {
            return self::STATE_LOGIN_REQUIRED;
        }
        if ($this->verificationService->isRedeemableBy($customerId, $token)) {
            return self::STATE_CONFIRM;
        }

        return $this->verificationService->isPending($customerId) ? self::STATE_INVALID : self::STATE_DONE;
    }

    private function renderState(ServerRequestInterface $request, string $state, string $token = ''): ResponseInterface
    {
        $base = StorefrontWebContextHelper::buildAuthViewData(
            $request,
            $this->catalogService,
            $this->cartService,
            $this->sessionManager,
            $this->session
        );
        $html = $this->twig->render(self::VIEW, array_merge($base, [
            'verify_state'     => $state,
            'token'            => $token,
            'login_return_url' => self::ROUTE_VERIFY . ($token !== '' ? '?token=' . rawurlencode($token) : ''),
        ]));

        return StorefrontWebContextHelper::createHtmlResponse(
            $this->responseFactory,
            $html,
            $state === self::STATE_INVALID ? 400 : 200
        );
    }
}
