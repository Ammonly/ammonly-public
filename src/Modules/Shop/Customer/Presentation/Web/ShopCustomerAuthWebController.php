<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\{
    Http\ClientIpResolver, Http\LoginErrorCodeAllowlist, Mfa\MfaTicketIssuerInterface, Mfa\MfaTicketService,
    Sso\Application\Service\SsoPublicProviderCatalogService
};
use App\Core\Session\Domain\Model\SessionAuthMethod;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Security\{Application\Service\AccountLockoutManager, Domain\Model\AccountLockout};
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Cart\Application\Service\{ShopCartService, ShopCartSyncCoordinator};
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Customer\Application\DTO\{ShopCustomerLoginDto, ShopCustomerRegisterDto};
use App\Modules\Shop\Customer\Application\Service\{
    ShopCustomerAccountService, ShopCustomerEmailVerificationService, ShopCustomerRegistrationMailerService,
    ShopCustomerSessionManager
};
use App\Modules\Shop\Customer\Domain\Model\ShopCustomer;
use App\Modules\Shop\Newsletter\Application\{DTO\ShopNewsletterSubscribeDto, Service\ShopNewsletterService};
use App\Modules\Shop\Presentation\Service\StorefrontWebContextHelper;
use App\Modules\User\{
    Application\DTO\MfaVerifyRequestDto, Application\Service\UserMfaDeviceServiceInterface,
    Presentation\Api\AuthMfaTicketManager
};
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Closure, Exception, InvalidArgumentException;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Twig\Environment;
use Yiisoft\Session\SessionInterface;
use Yiisoft\Translator\TranslatorInterface;

/** Storefront Web controller for customer authentication (login, MFA, SSO buttons, register, logout). */
final readonly class ShopCustomerAuthWebController
{
    private const string COOKIE_NAME = 'ammonly_cart_id';
    private const string ROUTE_ACCOUNT = '/shop/account';
    private const string ROUTE_LOGIN = '/shop/login';
    private const string ROUTE_LOGIN_MFA = '/shop/login/mfa';
    private const string VIEW_LOGIN = 'shop/account/login.twig';
    private const string VIEW_MFA = 'shop/account/mfa_verify.twig';
    private const string LOCKOUT_MSG =
        'Account is temporarily locked due to failed login attempts. Please try again later.';

    /** @param Closure(string, string, ?string, ?int, int): void|null $failedAttemptRecorder */
    public function __construct(
        private ShopCustomerAccountService $customerService, private ShopCatalogService $catalogService,
        private ShopCartService $cartService, private Environment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ShopCustomerSessionManager $sessionManager = new ShopCustomerSessionManager(),
        private ?SessionInterface $session = null,
        private RequestValidationService $validationService = new RequestValidationService(),
        private ?StorefrontConfigService $configService = null,
        private ?ShopNewsletterService $newsletterService = null,
        private ?UserMfaDeviceServiceInterface $mfaService = null,
        private ?MfaTicketIssuerInterface $mfaTicketIssuer = null,
        private ?SsoPublicProviderCatalogService $ssoProviderCatalog = null,
        private ?AccountLockoutManager $lockoutManager = null, private ?Closure $failedAttemptRecorder = null,
        private ?ShopCustomerRegistrationMailerService $registrationMailer = null,
        private ?TranslatorInterface $translator = null,
        private ?ShopCustomerEmailVerificationService $emailVerification = null,
    ) {}

    public function loginForm(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->sessionManager->getAuthenticatedCustomerId($request, $this->session) !== null) {
            return $this->redirect(self::ROUTE_ACCOUNT);
        }
        $q = $request->getQueryParams();
        $notice = (string) ($q['notice'] ?? '');
        $loc = StorefrontWebContextHelper::resolveShopLocale($request);

        return $this->renderTemplate($request, self::VIEW_LOGIN, [
            'error_msg'   => LoginErrorCodeAllowlist::message($q['error'] ?? null, $this->translator, $loc),
            'info_msg'    => $notice === 'check_email' ? StorefrontWebContextHelper::translateShopKey(
                $this->translator, 'auth_notice_check_email', $loc,
                'Check your email inbox for account access and password setup instructions.'
            ) : null,
            'success_msg' => $notice === 'password_reset_complete' ? StorefrontWebContextHelper::translateShopKey(
                $this->translator, 'auth_notice_password_reset_complete', $loc,
                'Your password has been updated. You can now sign in.'
            ) : null,
        ]);
    }

    public function login(ServerRequestInterface $request): ResponseInterface { return $this->loginSubmit($request); }
    public function register(ServerRequestInterface $r): ResponseInterface { return $this->registerSubmit($r); }

    public function loginSubmit(ServerRequestInterface $request): ResponseInterface
    {
        $val = $this->validationService->validateRequest($request, ShopCustomerLoginDto::class);
        $err = ['error_msg' => $val->getFirstError() ?? 'Invalid data.'];
        return (!$val->isValid || !$val->dto instanceof ShopCustomerLoginDto)
            ? $this->renderTemplate($request, self::VIEW_LOGIN, $err, 400)
            : $this->processLoginDto($request, $val->dto);
    }

    private function processLoginDto(ServerRequestInterface $request, ShopCustomerLoginDto $dto): ResponseInterface
    {
        $email = strtolower(trim($dto->email));
        $ip = ClientIpResolver::fromEnvironment()->resolve($request);
        $userAgent = trim($request->getHeaderLine('User-Agent')) ?: null;
        $knownId = $this->customerService->findCustomerByEmail($email)?->id;
        $locked = $this->checkPreAuthLockout($request, $email, $ip, self::VIEW_LOGIN, [], $knownId);
        if ($locked !== null) { return $locked; }
        $customer = $this->customerService->authenticate($dto->email, $dto->password)
            ?? $this->tryConfirmPendingEmailOnLogin($request, $dto);
        return $customer === null
            ? $this->handleFailedPasswordAttempt($request, $email, $ip, $userAgent, $knownId)
            : $this->finalizeCustomerWebLogin($request, $customer);
    }

    private function tryConfirmPendingEmailOnLogin(
        ServerRequestInterface $req, ShopCustomerLoginDto $dto
    ): ?ShopCustomer {
        $retUrl = StorefrontWebContextHelper::resolveSafeShopReturnUrl($req, self::ROUTE_ACCOUNT);
        if ($this->emailVerification === null || !str_starts_with($retUrl, '/shop/verify-email?')) {
            return null;
        }
        parse_str((string) parse_url($retUrl, PHP_URL_QUERY), $q);
        $tok = trim((string) ($q['token'] ?? ''));
        $cand = $tok !== '' ? $this->customerService->authenticatePasswordOnly($dto->email, $dto->password) : null;
        if ($cand === null || !$this->emailVerification->confirm($cand->id, $tok)) {
            return null;
        }
        $this->customerService->confirmEmailOwnership($cand->id, $this->session?->getId());

        return $this->customerService->authenticate($dto->email, $dto->password);
    }

    private function finalizeCustomerWebLogin(ServerRequestInterface $req, ShopCustomer $customer): ResponseInterface
    {
        $returnUrl = StorefrontWebContextHelper::resolveSafeShopReturnUrl($req, self::ROUTE_ACCOUNT);
        if ($this->mfaService !== null && $this->mfaTicketIssuer !== null
            && $this->mfaService->hasActiveMfa($customer->id)
        ) {
            $ticket = $this->mfaTicketIssuer->generateMfaTicket($customer->id, AppTier::shop()->tierId());
            $this->session?->remove('mfa_pending_auth_method');
            $this->session?->set('shop_mfa_ticket', $ticket);
            $this->session?->set('shop_mfa_return_url', $returnUrl);
            return $this->redirect(self::ROUTE_LOGIN_MFA);
        }

        return $this->completeSessionAndRedirect($req, $customer, $returnUrl);
    }

    public function mfaVerifyForm(ServerRequestInterface $request): ResponseInterface
    {
        $ticket = $this->resolveSessionMfaTicket();
        return $ticket === '' ? $this->redirect(self::ROUTE_LOGIN)
            : $this->renderTemplate($request, self::VIEW_MFA, ['mfa_ticket' => $ticket, 'error_msg' => null]);
    }

    public function mfaVerifySubmit(ServerRequestInterface $request): ResponseInterface
    {
        $body = RequestValidationService::extractBody($request);
        $sessionTicket = $this->resolveSessionMfaTicket();
        $sub = isset($body['mfa_ticket']) && is_scalar($body['mfa_ticket']) ? trim((string) $body['mfa_ticket']) : '';
        $code = isset($body['code']) && is_scalar($body['code']) ? (string) $body['code'] : '';
        $mismatch = $sub !== '' && !hash_equals($sessionTicket, $sub);
        if ($sessionTicket === '' || $mismatch || $this->mfaService === null || $this->mfaTicketIssuer === null) {
            return $this->redirect(self::ROUTE_LOGIN);
        }
        $val = $this->validationService->validateRequest(
            $request->withParsedBody(['mfa_ticket' => $sessionTicket, 'code' => $code]), MfaVerifyRequestDto::class
        );
        if (!$val->isValid || !$val->dto instanceof MfaVerifyRequestDto) {
            $err = ['mfa_ticket' => $sessionTicket, 'error_msg' => $val->getFirstError() ?? 'Invalid MFA code.'];
            return $this->renderTemplate($request, self::VIEW_MFA, $err, 400);
        }
        return $this->verifyMfaTicketAndFactor($request, $sessionTicket, $val->dto, $this->mfaService);
    }

    private function verifyMfaTicketAndFactor(
        ServerRequestInterface $req, string $ticket, MfaVerifyRequestDto $dto, UserMfaDeviceServiceInterface $mfa
    ): ResponseInterface {
        $cid = $this->mfaTicketIssuer?->validateMfaTicket($dto->mfaTicket, AppTier::shop()->tierId());
        if ($cid === null) { $this->clearMfaSessionKeys(); return $this->redirect(self::ROUTE_LOGIN); }
        $ip = ClientIpResolver::fromEnvironment()->resolve($req);
        $locked = $this->checkPreAuthLockout($req, (string) $cid, $ip, self::VIEW_MFA, ['mfa_ticket' => $ticket], $cid);
        if ($locked !== null) { return $locked; }
        $factor = $this->sessionManager->verifyCustomerMfaFactor($mfa, $cid, $dto->code);
        return $factor !== null
            ? $this->finalizeMfaWebLogin($req, $dto->mfaTicket, $cid, $factor)
            : $this->handleFailedMfaAttempt($req, $ticket, $cid);
    }

    private function finalizeMfaWebLogin(
        ServerRequestInterface $request, string $mfaTicket, int $customerId, SessionAuthMethod $factor
    ): ResponseInterface {
        $customer = $this->customerService->getCustomer($customerId);
        $valid = $customer !== null && $customer->canAccessAuthenticatedAccount();
        if (!$valid || $this->consumeMfaTicketAtomically($mfaTicket) !== $customerId) {
            $this->clearMfaSessionKeys(true);
            return $this->redirect(self::ROUTE_LOGIN);
        }
        $retUrl = (string) ($this->session?->get('shop_mfa_return_url') ?? self::ROUTE_ACCOUNT);
        $method = $this->sessionManager->consumePendingMfaAuthMethod($this->session, $factor);
        $this->clearMfaSessionKeys();

        return $this->completeSessionAndRedirect($request, $customer, $retUrl ?: self::ROUTE_ACCOUNT, false, $method);
    }

    private function consumeMfaTicketAtomically(string $mfaTicket): ?int
    {
        $tid = AppTier::shop()->tierId();
        $iss = $this->mfaTicketIssuer;
        if ($iss instanceof MfaTicketService || $iss instanceof AuthMfaTicketManager) {
            return $iss->validateAndConsumeMfaTicket($mfaTicket, $tid);
        }
        $cid = $iss?->validateMfaTicket($mfaTicket, $tid);
        $cid !== null && $iss?->consumeMfaTicket($mfaTicket);
        return $cid;
    }

    private function clearMfaSessionKeys(bool $includePendingMethod = false): void
    {
        foreach (['shop_mfa_ticket', 'shop_mfa_methods', 'shop_mfa_return_url'] as $k) { $this->session?->remove($k); }
        $includePendingMethod && $this->session?->remove('mfa_pending_auth_method');
    }

    public function registerForm(ServerRequestInterface $request): ResponseInterface
    {
        return $this->sessionManager->getAuthenticatedCustomerId($request, $this->session) !== null
            ? $this->redirect(self::ROUTE_ACCOUNT)
            : $this->renderTemplate($request, 'shop/account/register.twig', ['error_msg' => null, 'form_data' => []]);
    }

    public function registerSubmit(ServerRequestInterface $request): ResponseInterface
    {
        $val = $this->validationService->validateRequest($request, ShopCustomerRegisterDto::class);
        if (!$val->isValid || !$val->dto instanceof ShopCustomerRegisterDto) {
            return $this->renderRegisterWithError($request, $val->getFirstError() ?? 'Invalid registration data.');
        }
        $err = $this->resolveRegisterPolicyError($val->dto);
        return $err !== null
            ? $this->renderRegisterWithError($request, $err, 422)
            : $this->completeWebRegistration($request, $val->dto);
    }

    private function resolveRegisterPolicyError(ShopCustomerRegisterDto $dto): ?string
    {
        if ($dto->passwordConfirm !== null && !hash_equals($dto->password, $dto->passwordConfirm)) {
            return 'Passwords do not match.';
        }
        return (($this->configService?->requireTermsAcceptance() ?? true) && !$dto->termsAccepted)
            ? 'You must accept the Terms of Service to create an account.' : null;
    }

    private function completeWebRegistration(
        ServerRequestInterface $request, ShopCustomerRegisterDto $dto
    ): ResponseInterface {
        $loc = StorefrontWebContextHelper::resolveShopLocale($request);
        $ip = ClientIpResolver::fromEnvironment()->resolve($request);
        $host = ClientIpResolver::fromEnvironment()->resolveHost($request);
        $existing = $this->customerService->findCustomerByEmail($dto->email);
        $ret = StorefrontWebContextHelper::resolveSafeShopReturnUrl($request, self::ROUTE_ACCOUNT);
        $checkEmailUrl = self::ROUTE_LOGIN . '?notice=check_email'
            . ($ret !== self::ROUTE_ACCOUNT ? '&return_url=' . rawurlencode($ret) : '');
        if ($existing !== null) {
            $this->registrationMailer?->sendExistingAccountRecoveryEmail(
                $existing, $ip, $request->getHeaderLine('User-Agent'), $loc, $host
            );
            return $this->redirect($checkEmailUrl);
        }
        try {
            $customer = $this->customerService->register($dto);
            $this->registrationMailer?->sendWelcomeEmail($customer, $loc, $host);
            $this->subscribeNewsletterSafely($dto, $customer, $loc, $ip, $host);
            return ($this->configService?->requireEmailVerificationBeforeLogin() ?? true)
                ? $this->redirect($checkEmailUrl)
                : $this->completeSessionAndRedirect($request, $customer, $ret, true);
        } catch (InvalidArgumentException $e) {
            return $this->renderRegisterWithError($request, $e->getMessage());
        }
    }

    private function completeSessionAndRedirect(
        ServerRequestInterface $request, ShopCustomer $customer, string $targetUrl, bool $isReg = false,
        SessionAuthMethod $authMethod = SessionAuthMethod::PasswordLogin
    ): ResponseInterface {
        if ($this->session !== null) {
            $this->sessionManager->loginWithAudit($this->session, $customer, $request, $isReg, $authMethod);
        }
        $rawGuest = (string) ($request->getCookieParams()[self::COOKIE_NAME] ?? '');
        $guestTok = \App\Modules\Shop\Cart\Application\Support\ShopCartCookieToken::isValid($rawGuest) ? $rawGuest : '';
        $merged = $this->cartService->bindCustomerCartOnLogin($guestTok, $customer->id);
        return ShopCartSyncCoordinator::attachMergedCartCookie($request, $this->redirect($targetUrl), $merged);
    }

    private function subscribeNewsletterSafely(
        ShopCustomerRegisterDto $dto, ShopCustomer $customer, string $locale, string $ip, string $host
    ): void {
        if (!$dto->newsletterOptIn || $this->newsletterService === null) {
            return;
        }
        try {
            $sub = new ShopNewsletterSubscribeDto(
                $customer->email, $customer->firstName ?? '', $customer->lastName, null, 'shop_register'
            );
            $this->newsletterService->requestSubscription($sub, $locale, $ip, $host, $customer->id);
        } catch (Exception $e) {
            error_log('[ShopCustomerAuthWebController] Newsletter opt-in failed: ' . $e->getMessage());
        }
    }

    public function logout(?ServerRequestInterface $request = null): ResponseInterface
    {
        $this->session !== null && $this->sessionManager->logout($this->session, $request);
        return $this->redirect('/shop')->withHeader('Clear-Site-Data', '"storage"')->withAddedHeader(
            'Set-Cookie', StorefrontWebContextHelper::buildExpiredCartCookieHeader($request, self::COOKIE_NAME)
        );
    }

    /** @param array<string, mixed> $extra */
    private function checkPreAuthLockout(
        ServerRequestInterface $req, string $email, string $ip,
        string $template = self::VIEW_LOGIN, array $extra = [], ?int $knownId = null
    ): ?ResponseInterface {
        if ($this->lockoutManager === null) { return null; }
        if ($this->lockoutManager->isIpBlocked($ip)) {
            $msg = 'Too many failed login attempts from your IP address. Please try again later.';
            return $this->renderTemplate($req, $template, array_merge($extra, ['error_msg' => $msg]), 423);
        }
        $lock = $this->lockoutManager->checkActiveLockout($email, $knownId);
        return $lock !== null ? $this->buildLockedResponse($req, $template, $extra, $lock) : null;
    }

    private function handleFailedPasswordAttempt(
        ServerRequestInterface $req, string $email, string $ip, ?string $ua, ?int $knownId = null
    ): ResponseInterface {
        $this->failedAttemptRecorder !== null && ($this->failedAttemptRecorder)($email, $ip, $ua, $knownId, 1);
        $lock = $this->lockoutManager?->recordFailedAttemptAndEvaluate($email, $ip, $ua, $knownId);
        return $lock !== null ? $this->buildLockedResponse($req, self::VIEW_LOGIN, [], $lock)
            : $this->renderTemplate($req, self::VIEW_LOGIN, ['error_msg' => 'Invalid email address or password.'], 400);
    }

    private function handleFailedMfaAttempt(ServerRequestInterface $req, string $ticket, int $id): ResponseInterface
    {
        $ip = ClientIpResolver::fromEnvironment()->resolve($req);
        $ua = trim($req->getHeaderLine('User-Agent')) ?: null;
        $this->failedAttemptRecorder !== null && ($this->failedAttemptRecorder)((string) $id, $ip, $ua, $id, 3);
        $lock = $this->lockoutManager?->recordFailedMfaAttemptAndEvaluate((string) $id, $ip, $ua, $id);
        if ($lock !== null) {
            $this->mfaTicketIssuer?->consumeMfaTicket($ticket);
            $this->session?->remove('shop_mfa_ticket');
        }
        return $lock === null
            ? $this->renderTemplate(
                $req, self::VIEW_MFA, ['mfa_ticket' => $ticket, 'error_msg' => 'Invalid MFA verification code.'], 400
            )
            : $this->buildLockedResponse($req, self::VIEW_MFA, ['mfa_ticket' => $ticket], $lock);
    }

    /** @param array<string, mixed> $extra */
    private function buildLockedResponse(
        ServerRequestInterface $req, string $template, array $extra, AccountLockout $lockout
    ): ResponseInterface {
        $rem = max(0, $lockout->getRemainingSeconds());
        $resp = $this->renderTemplate($req, $template, array_merge($extra, ['error_msg' => self::LOCKOUT_MSG]), 423);
        return $rem > 0 ? $resp->withHeader('Retry-After', (string) $rem) : $resp;
    }

    private function renderRegisterWithError(ServerRequestInterface $r, string $err, int $code = 400): ResponseInterface
    {
        $ctx = ['error_msg' => $err, 'form_data' => RequestValidationService::extractBody($r)];
        return $this->renderTemplate($r, 'shop/account/register.twig', $ctx, $code);
    }

    /** @param array<string, mixed> $extra */
    private function renderTemplate(
        ServerRequestInterface $req, string $template, array $extra, int $status = 200
    ): ResponseInterface {
        $base = StorefrontWebContextHelper::buildAuthViewData(
            $req, $this->catalogService, $this->cartService, $this->sessionManager,
            $this->session, $this->ssoProviderCatalog, self::ROUTE_ACCOUNT
        );
        return StorefrontWebContextHelper::createHtmlResponse(
            $this->responseFactory, $this->twig->render($template, array_merge($base, $extra)), $status
        );
    }

    private function resolveSessionMfaTicket(): string {
        $t = $this->session?->get('shop_mfa_ticket'); return is_string($t) ? $t : '';
    }
    private function redirect(string $u): ResponseInterface {
        return $this->responseFactory->createResponse(302)->withHeader('Location', $u);
    }
}
