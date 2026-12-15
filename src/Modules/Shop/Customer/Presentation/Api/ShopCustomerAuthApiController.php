<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Mfa\MfaTicketIssuerInterface;
use App\Core\Session\Domain\Model\SessionAuthMethod;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Security\Application\Service\AccountLockoutManager;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Cart\Application\Service\{ShopCartService, ShopCartSyncCoordinator};
use App\Modules\Shop\Customer\Application\DTO\{ShopCustomerLoginDto, ShopCustomerRegisterDto};
use App\Modules\Shop\Customer\Application\Service\{
    ShopCustomerAccountService, ShopCustomerRegistrationMailerService, ShopCustomerSessionManager
};
use App\Modules\Shop\Customer\Domain\Model\ShopCustomer;
use App\Modules\Shop\Newsletter\Application\{DTO\ShopNewsletterSubscribeDto, Service\ShopNewsletterService};
use App\Modules\User\Application\{
    DTO\MfaVerifyRequestDto, Service\PasswordResetServiceInterface, Service\UserMfaDeviceServiceInterface
};
use App\Shared\Infrastructure\{Http\ApiResponseTrait, Validation\RequestValidationService};
use Closure;
use Exception;
use InvalidArgumentException;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Yiisoft\Session\SessionInterface;

/**
 * Dedicated REST API controller for customer registration, authentication, MFA, lockout defense, and logout.
 */
final readonly class ShopCustomerAuthApiController
{
    use ApiResponseTrait;

    private const string COOKIE_CART = 'ammonly_cart_id';

    /**
     * @param Closure(string, string, ?string, ?int, int): void|null $failedAttemptRecorder
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ShopCustomerAccountService $customerService,
        private ShopCustomerSessionManager $sessionManager = new ShopCustomerSessionManager(),
        private ?SessionInterface $session = null,
        private RequestValidationService $validationService = new RequestValidationService(),
        private ?StorefrontConfigService $configService = null,
        private ?ShopNewsletterService $newsletterService = null,
        private ?UserMfaDeviceServiceInterface $mfaService = null,
        private ?MfaTicketIssuerInterface $mfaTicketIssuer = null,
        private ?AccountLockoutManager $lockoutManager = null,
        private ?Closure $failedAttemptRecorder = null,
        private ?ShopCustomerRegistrationMailerService $registrationMailer = null,
        private ?ShopCartService $cartService = null,
        private ?PasswordResetServiceInterface $passwordResetService = null
    ) {}

    /** POST /api/v1/shop/auth/register */
    public function register(ServerRequestInterface $request): ResponseInterface
    {
        $normalized = ShopCustomerRegisterDto::normalizeRequestData((array) $request->getParsedBody());
        $valResult = $this->validationService->validateRequest(
            $request->withParsedBody($normalized),
            ShopCustomerRegisterDto::class
        );
        if (!$valResult->isValid || !$valResult->dto instanceof ShopCustomerRegisterDto) {
            $msg = $valResult->getFirstError() ?? 'Invalid registration data.';
            return $this->jsonError($this->responseFactory, $msg, 400);
        }

        $policyError = $this->resolveRegisterPreconditionError($valResult->dto);
        if ($policyError !== null) {
            return $this->jsonError($this->responseFactory, $policyError, 422);
        }

        return $this->completeRegistration($request, $valResult->dto);
    }

    private function resolveRegisterPreconditionError(ShopCustomerRegisterDto $dto): ?string
    {
        if ($dto->passwordConfirm !== null && !hash_equals($dto->password, $dto->passwordConfirm)) {
            return 'Passwords do not match.';
        }
        if (($this->configService?->requireTermsAcceptance() ?? true) && !$dto->termsAccepted) {
            return 'You must accept the Terms of Service to create an account.';
        }

        return null;
    }

    private function completeRegistration(
        ServerRequestInterface $request, ShopCustomerRegisterDto $dto
    ): ResponseInterface {
        $defaultLoc = $this->configService?->defaultLocale() ?? 'en';
        $rawLoc = strtolower(substr(trim((string) ($request->getAttribute('storefront_locale') ?? '')), 0, 2));
        $locale = preg_match('/^[a-z]{2}$/', $rawLoc) === 1 ? $rawLoc : $defaultLoc;
        $ip = ClientIpResolver::fromEnvironment()->resolve($request);
        $host = $request->getUri()->getHost();
        $existing = $this->customerService->findCustomerByEmail($dto->email);
        if ($existing !== null) {
            return $this->handleExistingAccountRegistration($request, $existing, $dto, $locale, $ip, $host);
        }

        try {
            $customer = $this->customerService->register($dto);
            $this->registrationMailer?->sendWelcomeEmail($customer, $locale, $host);
            $this->subscribeNewsletterSafely($dto, $customer, $locale, $ip, $host);
            $requireVer = $this->configService?->requireEmailVerificationBeforeLogin() ?? true;

            return $requireVer
                ? $this->jsonSuccess($this->responseFactory, [
                    'message'              =>
                        'Registration submitted. Check your email inbox for verification instructions.',
                    'verification_pending' => true,
                ], 201)
                : $this->completeApiAuthResponse($request, $customer, 'Registration successful.', 201, true);
        } catch (InvalidArgumentException $e) {
            return $this->jsonError($this->responseFactory, $e->getMessage(), 400);
        }
    }

    private function handleExistingAccountRegistration(
        ServerRequestInterface $request, ShopCustomer $existing, ShopCustomerRegisterDto $dto,
        string $locale, string $ip, string $host
    ): ResponseInterface {
        $claimed = $this->tryClaimUnverifiedGuest($request, $existing, $dto, $ip);
        if ($claimed !== null) {
            $this->registrationMailer?->sendWelcomeEmail($claimed, $locale, $host);
            $this->subscribeNewsletterSafely($dto, $claimed, $locale, $ip, $host);

            return $this->completeApiAuthResponse($request, $claimed, 'Registration successful.', 201, true);
        }
        $this->registrationMailer?->sendExistingAccountRecoveryEmail(
            $existing, $ip, $request->getHeaderLine('User-Agent'), $locale, $host
        );

        return $this->jsonSuccess($this->responseFactory, [
            'message'              => 'Registration submitted. Check your email inbox for verification instructions.',
            'verification_pending' => true,
        ], 201);
    }

    private function tryClaimUnverifiedGuest(
        ServerRequestInterface $request, ShopCustomer $existing, ShopCustomerRegisterDto $dto, string $ip
    ): ?ShopCustomer {
        if (!$existing->isUnverifiedGuest() || $dto->claimToken === '' || $this->passwordResetService === null) {
            return null;
        }
        $tok = $this->passwordResetService->validateToken($dto->claimToken);
        if (($tok['valid'] ?? false) !== true || (int) ($tok['user_id'] ?? 0) !== $existing->id) {
            return null;
        }
        $reset = $this->passwordResetService->completePasswordReset(
            $dto->claimToken, $dto->password, $ip, $request->getHeaderLine('User-Agent')
        );

        return ($reset['success'] ?? false) === true
            ? $this->customerService->activateGuestClaim($existing->id, $dto)
            : null;
    }

    private function completeApiAuthResponse(
        ServerRequestInterface $request, ShopCustomer $customer, string $message,
        int $status = 200, bool $isRegistration = false,
        SessionAuthMethod $authMethod = SessionAuthMethod::PasswordLogin
    ): ResponseInterface {
        if ($this->session !== null) {
            $this->sessionManager->loginWithAudit($this->session, $customer, $request, $isRegistration, $authMethod);
        }
        $guestToken = (string) ($request->getCookieParams()[self::COOKIE_CART] ?? '');
        $mergedCart = $this->cartService?->bindCustomerCartOnLogin($guestToken, $customer->id);
        $response = $this->jsonSuccess($this->responseFactory, [
            'message' => $message,
            'user_id' => $customer->id,
            'email'   => $customer->email,
            'name'    => $customer->fullName(),
        ], $status);

        return ShopCartSyncCoordinator::attachMergedCartCookie($request, $response, $mergedCart);
    }

    private function subscribeNewsletterSafely(
        ShopCustomerRegisterDto $dto, ShopCustomer $customer, string $locale, string $ip, string $host
    ): void {
        if (!$dto->newsletterOptIn || $this->newsletterService === null) {
            return;
        }
        try {
            $subDto = new ShopNewsletterSubscribeDto(
                email: $customer->email,
                firstName: $customer->firstName ?? '',
                lastName: $customer->lastName,
                source: 'shop_api_register'
            );
            $this->newsletterService->requestSubscription($subDto, $locale, $ip, $host, $customer->id);
        } catch (Exception $e) {
            error_log('[ShopCustomerAuthApiController] Newsletter opt-in failed: ' . $e->getMessage());
        }
    }

    /**
     * Authenticates customer with AccountLockoutManager pre-check and failed-attempt evaluation.
     *
     * POST /api/v1/shop/auth/login
     */
    public function login(ServerRequestInterface $request): ResponseInterface
    {
        $valResult = $this->validationService->validateRequest($request, ShopCustomerLoginDto::class);
        if (!$valResult->isValid || !$valResult->dto instanceof ShopCustomerLoginDto) {
            $msg = $valResult->getFirstError() ?? 'Invalid credentials payload.';
            return $this->jsonError($this->responseFactory, $msg, 400);
        }

        return $this->authenticateLoginDto($request, $valResult->dto);
    }

    private function authenticateLoginDto(
        ServerRequestInterface $request,
        ShopCustomerLoginDto $dto
    ): ResponseInterface {
        $normalizedEmail = strtolower(trim($dto->email));
        $ipAddress = ClientIpResolver::fromEnvironment()->resolve($request);
        $userAgent = $this->extractUserAgent($request);
        $knownId = $this->customerService->findCustomerByEmail($normalizedEmail)?->id;

        $preCheckResponse = $this->checkPreAuthLockout($normalizedEmail, $ipAddress, $userAgent, $knownId);
        if ($preCheckResponse !== null) {
            return $preCheckResponse;
        }

        $customer = $this->customerService->authenticate($dto->email, $dto->password);
        if ($customer === null) {
            return $this->handleFailedPasswordAttempt($normalizedEmail, $ipAddress, $userAgent, $knownId);
        }

        return $this->completeAuthenticatedLogin($request, $customer);
    }

    private function completeAuthenticatedLogin(
        ServerRequestInterface $request,
        \App\Modules\Shop\Customer\Domain\Model\ShopCustomer $customer
    ): ResponseInterface {
        if ($this->mfaService !== null && $this->mfaTicketIssuer !== null
            && $this->mfaService->hasActiveMfa($customer->id)
        ) {
            $this->session?->remove('mfa_pending_auth_method');
            $ticket = $this->mfaTicketIssuer->generateMfaTicket($customer->id, AppTier::shop()->tierId());

            return $this->buildJsonResponse($this->responseFactory, [
                'status'       => true,
                'success'      => true,
                'mfa_required' => true,
                'mfa_ticket'   => $ticket,
                'message'      => 'Two-factor authentication code required.',
            ], 200);
        }

        return $this->completeApiAuthResponse($request, $customer, 'Logged in successfully.');
    }

    /**
     * Verifies a second-factor TOTP or recovery code for a Shop customer (`s_`).
     *
     * POST /api/v1/shop/auth/mfa-verify
     */
    public function mfaVerify(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->mfaService === null || $this->mfaTicketIssuer === null) {
            return $this->jsonError($this->responseFactory, 'Shop MFA verification is unavailable.', 503);
        }

        $valResult = $this->validationService->validateRequest($request, MfaVerifyRequestDto::class);
        if (!$valResult->isValid || !$valResult->dto instanceof MfaVerifyRequestDto) {
            $msg = $valResult->getFirstError() ?? 'Missing MFA ticket or verification code.';
            return $this->jsonError($this->responseFactory, $msg, 400);
        }

        return $this->verifyCustomerMfaDto($request, $valResult->dto);
    }

    private function verifyCustomerMfaDto(
        ServerRequestInterface $request,
        MfaVerifyRequestDto $dto
    ): ResponseInterface {
        $customerId = $this->mfaTicketIssuer?->validateMfaTicket($dto->mfaTicket, AppTier::shop()->tierId());
        if ($customerId === null) {
            return $this->jsonError($this->responseFactory, 'Invalid or expired MFA ticket.', 401);
        }

        $ipAddress = ClientIpResolver::fromEnvironment()->resolve($request);
        $userAgent = $this->extractUserAgent($request);
        $preCheckResponse = $this->checkPreAuthLockout((string) $customerId, $ipAddress, $userAgent, $customerId);
        if ($preCheckResponse !== null) {
            return $preCheckResponse;
        }

        $factor = $this->sessionManager->verifyCustomerMfaFactor($this->mfaService, $customerId, $dto->code);

        return $factor !== null
            ? $this->finalizeMfaLogin($request, $dto->mfaTicket, $customerId, $factor)
            : $this->handleFailedMfaAttempt($request, $customerId, $dto->mfaTicket);
    }

    private function finalizeMfaLogin(
        ServerRequestInterface $request, string $mfaTicket, int $customerId, SessionAuthMethod $factor
    ): ResponseInterface {
        $customer = $this->customerService->getCustomer($customerId);
        if ($customer === null || !$customer->canAccessAuthenticatedAccount()) {
            $this->session?->remove('mfa_pending_auth_method');
            return $this->jsonError($this->responseFactory, 'Customer account is inactive.', 401);
        }

        $this->mfaTicketIssuer?->consumeMfaTicket($mfaTicket);
        $method = $this->sessionManager->consumePendingMfaAuthMethod($this->session, $factor);

        return $this->completeApiAuthResponse($request, $customer, 'MFA verification succeeded.', 200, false, $method);
    }

    /**
     * Terminates customer session and expires the shared `ammonly_cart_id` browser cookie.
     *
     * POST /api/v1/shop/auth/logout
     */
    public function logout(?ServerRequestInterface $request = null): ResponseInterface
    {
        if ($this->session !== null) {
            $this->sessionManager->logout($this->session, $request);
        }

        $isSecure = $request !== null && \App\Core\Security\Http\ClientIpResolver::isHttps($request);
        $secureSuffix = $isSecure ? '; Secure' : '';
        $expiredCookie = self::COOKIE_CART
            . '=; Path=/; Max-Age=0; Expires=Thu, 01 Jan 1970 00:00:00 GMT; HttpOnly; SameSite=Lax'
            . $secureSuffix;

        return $this->jsonSuccess($this->responseFactory, [
            'message' => 'Logged out successfully.',
        ], 200)->withHeader('Clear-Site-Data', '"storage"')->withAddedHeader('Set-Cookie', $expiredCookie);
    }

    private function lockoutResponder(): ShopCustomerAuthLockoutResponder
    {
        return new ShopCustomerAuthLockoutResponder(
            $this->responseFactory,
            $this->lockoutManager,
            $this->failedAttemptRecorder
        );
    }

    private function checkPreAuthLockout(
        string $normalizedEmail,
        string $ipAddress,
        ?string $userAgent,
        ?int $knownId = null
    ): ?ResponseInterface {
        return $this->lockoutResponder()->checkPreAuthLockout($normalizedEmail, $ipAddress, $userAgent, $knownId);
    }

    private function handleFailedPasswordAttempt(
        string $normalizedEmail,
        string $ipAddress,
        ?string $userAgent,
        ?int $knownId = null
    ): ResponseInterface {
        return $this->lockoutResponder()->handleFailedPasswordAttempt(
            $normalizedEmail, $ipAddress, $userAgent, $knownId
        );
    }

    private function handleFailedMfaAttempt(
        ServerRequestInterface $request, int $customerId, string $mfaTicket = ''
    ): ResponseInterface {
        return $this->lockoutResponder()->handleFailedMfaAttempt(
            $request, $customerId, $this->mfaTicketIssuer, $mfaTicket
        );
    }

    private function extractUserAgent(ServerRequestInterface $request): ?string
    {
        $ua = trim($request->getHeaderLine('User-Agent'));

        return $ua !== '' ? $ua : null;
    }
}
