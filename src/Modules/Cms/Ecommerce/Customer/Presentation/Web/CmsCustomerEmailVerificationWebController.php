<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsCartService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Customer\Application\DTO\CmsCustomerEmailVerificationConfirmDto;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerAccountService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerEmailVerificationService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerRegistrationMailerService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsWebContextHelper;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment;
use Yiisoft\Session\SessionInterface;

/**
 * Storefront Web controller for the `/cms/verify-email` e-mail ownership confirmation flow.
 *
 * `GET` only renders a confirmation form (mail scanners prefetch e-mailed links); the confirmation happens on
 * `POST` and only inside the session of the account the link was issued for.
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Presentation\Web
 */
final readonly class CmsCustomerEmailVerificationWebController
{
    public const string STATE_LOGIN_REQUIRED = 'login_required';
    public const string STATE_CONFIRM = 'confirm';
    public const string STATE_DONE = 'done';
    public const string STATE_INVALID = 'invalid';
    public const string STATE_RESENT = 'resent';
    public const string STATE_RESEND_WAIT = 'resend_wait';

    private const string VIEW = 'cms/account/verify_email.twig';
    private const string ROUTE_VERIFY = '/cms/verify-email';

    public function __construct(
        private CmsCustomerEmailVerificationService $verificationService,
        private CmsCustomerAccountService $customerService,
        private CmsCatalogService $catalogService,
        private CmsCartService $cartService,
        private Environment $twig,
        private ResponseFactoryInterface $responseFactory,
        private CmsCustomerSessionManager $sessionManager = new CmsCustomerSessionManager(),
        private ?SessionInterface $session = null,
        private ?CmsCustomerRegistrationMailerService $registrationMailer = null,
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
            CmsCustomerEmailVerificationConfirmDto::class
        );
        $token = $validation->dto instanceof CmsCustomerEmailVerificationConfirmDto ? $validation->dto->token : '';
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
            CmsWebContextHelper::resolveShopLocale($request),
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
        $base = CmsWebContextHelper::buildAuthViewData(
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

        return CmsWebContextHelper::createHtmlResponse(
            $this->responseFactory,
            $html,
            $state === self::STATE_INVALID ? 400 : 200
        );
    }
}
