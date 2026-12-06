<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sso\Domain\Repository\SsoProviderRepositoryInterface;
use App\Core\Template\Application\Service\TierShellTemplateResolver;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Modules\User\Application\DTO\LoginRequestDto;
use App\Modules\User\Application\DTO\WebMfaVerifyRequestDto;
use App\Modules\User\Application\Service\UiModeResolver;
use App\Modules\User\Presentation\Api\AuthApiController;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use App\Shared\Utils\JsonArrayHelper;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/** Authentication Controller for Guest Zone. */
readonly class AuthController
{
    private const string CONTENT_TYPE_HTML = 'text/html; charset=utf-8';
    private const string ROUTE_LOGIN = '/login';
    private const string TEMPLATE_LOGIN = 'auth/login.twig';
    private const string TEMPLATE_MFA_VERIFY = 'auth/mfa_verify.twig';

    private const string MSG_INVALID_LOGIN = 'Invalid login or password.';

    /** @var array<string, string> Strict allowlist of query error codes mapped to safe server-side messages. */
    private const array ALLOWED_LOGIN_ERROR_CODES = [
        'session_expired'               => 'Your session has expired. Please sign in again.',
        'invalid_credentials'           => self::MSG_INVALID_LOGIN,
        'account_locked'                => 'Account is temporarily locked due to multiple failed login attempts.',
        'sso_failed'                    => 'Single sign-on authentication failed. Please try again.',
        'sso_ip_blocked'                => 'Too many failed login attempts from this IP. Please try again later.',
        'sso_initiation_failed'         => 'Unable to start single sign-on authentication.',
        'sso_idp_denied'                => 'Authentication was cancelled or denied by the identity provider.',
        'sso_invalid_callback'          => 'Invalid single sign-on callback response.',
        'sso_authentication_failed'     => 'Single sign-on authentication failed. Please try again.',
        'sso_invalid_saml_response'     => 'Invalid SAML authentication response.',
        'sso_saml_validation_failed'    => 'SAML authentication validation failed.',
        'sso_step_up_identity_mismatch' => 'Re-authentication identity did not match your active session.',
    ];

    private AuthSessionEstablisher $sessionEstablisher;
    private RequestValidationService $validationService;
    private PasswordResetWebController $passwordResetController;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private TwigEnvironment $twig,
        private AuthApiController $authApiController,
        private CurrentUser $currentUser,
        private ?SessionInterface $session = null,
        private ?SsoProviderRepositoryInterface $ssoProviderRepository = null,
        private ?TierShellTemplateResolver $shellTemplateResolver = null,
        ?RequestValidationService $validationService = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->sessionEstablisher = new AuthSessionEstablisher(
            $this->responseFactory, $this->currentUser, $this->session
        );
        $this->passwordResetController = new PasswordResetWebController(
            $this->responseFactory, $this->twig, $this->authApiController, $this->session,
            fn(?ServerRequestInterface $req): array => $this->buildGuestUiVars($req),
            fn(?ServerRequestInterface $req): string => $this->sessionEstablisher->resolveBasePath($req),
            fn(?string $msg, ?ServerRequestInterface $req): ResponseInterface => $this->loginForm($msg, $req),
            $this->validationService
        );
    }

    /** Renders login form for guest users with strict error-code allowlisting. */
    public function loginForm(
        ?string $successMessage = null,
        ?ServerRequestInterface $request = null
    ): ResponseInterface {
        $prefs = $this->resolveSessionGuestPrefs($request);
        UiPreferencesContract::persistQueryOverrides($request, $this->session);
        $rawErrorCode = strtolower(trim((string) (($request?->getQueryParams() ?? [])['error'] ?? '')));
        $safeError = self::ALLOWED_LOGIN_ERROR_CODES[$rawErrorCode] ?? null;

        $response = $this->htmlResponse($this->twig->render(
            self::TEMPLATE_LOGIN,
            $this->buildGuestUiVars($request, $prefs) + ['error' => $safeError, 'success' => $successMessage]
        ));

        $tierValue = $this->sessionEstablisher->resolveTier($request)->value;

        return UiPreferencesContract::appendQueryOverrideCookies($response, $request, $tierValue);
    }

    /** Handles submitted login credentials via centralized DTO validation and AuthApiController. */
    public function loginSubmit(ServerRequestInterface $request): ResponseInterface
    {
        $prefs = UiPreferencesContract::resolveSubmittedPreferences(
            $request,
            $this->session,
            UiModeResolver::resolve($request, $this->session),
            $this->sessionEstablisher->resolveAllowedLocales($this->twig)
        );
        $validation = $this->validationService->validateRequest($request, LoginRequestDto::class);
        if (!$validation->isValid() || !$validation->dto instanceof LoginRequestDto) {
            $err = $validation->getFirstError() ?? self::MSG_INVALID_LOGIN;
            $loginVars = $this->buildGuestUiVars($request, $prefs) + ['error' => $err];
            return $this->htmlResponse($this->twig->render(self::TEMPLATE_LOGIN, $loginVars), 422);
        }

        $apiResponse = $this->authApiController->login($request);
        $payload = JsonArrayHelper::decode((string) $apiResponse->getBody());
        $failure = $this->handleLoginFailure(
            $apiResponse->getStatusCode(), $payload, $validation->dto->email, $prefs, $request
        );
        if ($failure !== null) {
            return $failure;
        }

        return ($payload['mfa_required'] ?? false)
            ? $this->startMfaChallengeRedirect($payload, $prefs, $request)
            : $this->completePasswordLogin($payload, $prefs, $request);
    }

    /** Renders MFA verification form. */
    public function mfaVerifyForm(?ServerRequestInterface $request = null): ResponseInterface
    {
        $ticket = $this->resolveSessionMfaTicket();
        if ($ticket === '') {
            return $this->redirect($this->sessionEstablisher->resolveBasePath($request) . self::ROUTE_LOGIN);
        }

        return $this->renderMfaVerify($request, null, $ticket, 200);
    }

    /** Handles submitted MFA second factor verification code or WebAuthn passkey assertion via DTO validation. */
    public function mfaVerifySubmit(ServerRequestInterface $request): ResponseInterface
    {
        $validation = $this->validationService->validateRequest($request, WebMfaVerifyRequestDto::class);
        if (!$validation->isValid() || !$validation->dto instanceof WebMfaVerifyRequestDto) {
            $err = $validation->getFirstError() ?? 'Invalid MFA verification payload.';
            return $this->renderMfaVerify($request, $err, $this->resolveSessionMfaTicket(), 422);
        }

        $dto = $validation->dto;
        $ticket = $dto->mfaTicket !== '' ? $dto->mfaTicket : $this->resolveSessionMfaTicket();
        $apiResponse = $this->authApiController->mfaVerify(
            $request->withMethod('POST')->withParsedBody($dto->toApiPayload($ticket))
        );
        $statusCode = $apiResponse->getStatusCode();
        $payload = JsonArrayHelper::decode((string) $apiResponse->getBody());
        if ($statusCode === 423 || !empty($payload['locked'])) {
            $prefs = $this->resolveSessionGuestPrefs($request);
            $this->clearMfaSession();

            return $this->handleLoginFailure($statusCode, $payload, '', $prefs, $request)
                ?? $this->redirect($this->sessionEstablisher->resolveBasePath($request) . self::ROUTE_LOGIN);
        }

        return $this->finalizeMfaVerifyResponse($statusCode, $payload, $ticket, $request);
    }

    /** @param array<string, mixed> $payload */
    private function finalizeMfaVerifyResponse(
        int $statusCode,
        array $payload,
        string $ticket,
        ServerRequestInterface $request
    ): ResponseInterface {
        if ($statusCode !== 200 || !($payload['status'] ?? false)) {
            $err = (string) ($payload['message'] ?? 'Invalid MFA verification code.');
            return $this->renderMfaVerify($request, $err, $ticket, 400);
        }

        $prefs = $this->resolveSessionGuestPrefs($request);
        $this->clearMfaSession();

        return $this->applyUserLoginSession((array) ($payload['data'] ?? []), $prefs, $request);
    }

    /** @param array<string, mixed> $payload @param array<string, string> $prefs */
    private function startMfaChallengeRedirect(
        array $payload,
        array $prefs,
        ServerRequestInterface $request
    ): ResponseInterface {
        if ($this->session !== null) {
            $this->session->remove('mfa_pending_auth_method');
            $this->session->set('mfa_ticket', (string) ($payload['mfa_ticket'] ?? ''));
            $this->session->set('mfa_methods', (array) ($payload['mfa_methods'] ?? ['totp']));
            UiPreferencesContract::storeInSession($this->session, $prefs);
        }
        $baseAttr = $request->getAttribute('base_path');
        $mfaBase = is_string($baseAttr) && $baseAttr !== '' ? rtrim($baseAttr, '/') : '';

        return $this->redirect($mfaBase . '/mfa/verify');
    }

    /** @param array<string, mixed> $payload @param array<string, string> $prefs */
    private function completePasswordLogin(
        array $payload,
        array $prefs,
        ServerRequestInterface $request
    ): ResponseInterface {
        $userData = (array) ($payload['data'] ?? []);
        if (!empty($payload['mfa_enrollment_required'])) {
            $userData['mfa_enrollment_required'] = true;
        }

        return $this->applyUserLoginSession($userData, $prefs, $request);
    }

    private function renderMfaVerify(
        ?ServerRequestInterface $request,
        ?string $error,
        string $ticket,
        int $status
    ): ResponseInterface {
        $vars = $this->buildGuestUiVars($request) + [
            'error'       => $error,
            'mfa_ticket'  => $ticket,
            'mfa_methods' => $this->resolveSessionMfaMethods(),
        ];

        return $this->htmlResponse($this->twig->render(self::TEMPLATE_MFA_VERIFY, $vars), $status);
    }

    private function clearMfaSession(): void
    {
        $this->session?->remove('mfa_ticket');
        $this->session?->remove('mfa_methods');
        $this->session?->remove('mfa_pending_auth_method');
    }

    /** Renders forgot password request form. */
    public function forgotPasswordForm(?ServerRequestInterface $request = null): ResponseInterface
    {
        return $this->passwordResetController->forgotPasswordForm($request);
    }

    /** Handles forgot password request form submission. */
    public function forgotPasswordSubmit(ServerRequestInterface $request): ResponseInterface
    {
        return $this->passwordResetController->forgotPasswordSubmit($request);
    }

    /** Renders reset password form for user with valid link token. */
    public function resetPasswordForm(ServerRequestInterface $request): ResponseInterface
    {
        return $this->passwordResetController->resetPasswordForm($request);
    }

    /** Handles reset password form submission. */
    public function resetPasswordSubmit(ServerRequestInterface $request): ResponseInterface
    {
        return $this->passwordResetController->resetPasswordSubmit($request);
    }

    /** Logs out current user, records logout audit telemetry, and redirects to login page. */
    public function logout(?ServerRequestInterface $request = null): ResponseInterface
    {
        $this->authApiController->logout($request);
        $this->session?->destroy();
        if (session_status() === PHP_SESSION_ACTIVE) {
            // @codeCoverageIgnoreStart
            session_unset();
            session_destroy();
            // @codeCoverageIgnoreEnd
        }

        $this->currentUser->logout();
        $expireCookie = sprintf(
            '%s=; Path=/; Max-Age=0; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Secure; HttpOnly; SameSite=Strict',
            session_name() ?: 'PHPSESSID'
        );

        return $this->redirect($this->sessionEstablisher->resolveBasePath($request) . self::ROUTE_LOGIN)
            ->withAddedHeader('Set-Cookie', $expireCookie);
    }

    /** @param array<string, mixed> $payload @param array<string, string> $prefs */
    private function handleLoginFailure(
        int $statusCode,
        array $payload,
        string $loginIdentifier,
        array $prefs,
        ?ServerRequestInterface $request = null
    ): ?ResponseInterface {
        $uiVars = $this->buildGuestUiVars($request, $prefs);
        if ($statusCode === 423 || !empty($payload['locked'])) {
            return $this->htmlResponse($this->twig->render('auth/login_locked.twig', $uiVars + [
                'login' => $loginIdentifier, 'remaining_seconds' => (int) ($payload['remaining_seconds'] ?? 0),
                'locked_until' => $payload['locked_until'] ?? null,
                'allow_self_unlock' => (bool) ($payload['allow_self_unlock'] ?? false),
            ]), 423);
        }
        if ($statusCode !== 200 || !($payload['status'] ?? false)) {
            return $this->htmlResponse($this->twig->render(self::TEMPLATE_LOGIN, $uiVars + [
                'error' => $payload['message'] ?? self::MSG_INVALID_LOGIN,
            ]), 400);
        }

        return null;
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
    }

    private function redirect(string $location): ResponseInterface
    {
        return $this->responseFactory->createResponse(302)->withHeader('Location', $location);
    }

    /** @param array<string, mixed> $userData @param array<string, string> $prefs */
    private function applyUserLoginSession(
        array $userData,
        array $prefs = [],
        ?ServerRequestInterface $request = null
    ): ResponseInterface {
        if (!isset($userData['password_hash']) && !isset($userData['password_fingerprint'])) {
            $fp = $this->authApiController->resolveUserPasswordFingerprint(
                (int) ($userData['user_id'] ?? 0),
                (string) ($userData['email'] ?? $userData['username'] ?? '')
            );
            if ($fp !== null) {
                $userData['password_fingerprint'] = $fp;
            }
        }

        return $this->sessionEstablisher->establishAndRedirect(
            $userData, $this->sessionEstablisher->resolveTier($request),
            $this->sessionEstablisher->resolveBasePath($request) . '/dashboard',
            $prefs, $this->sessionEstablisher->resolveAllowedLocales($this->twig), $request
        );
    }

    private function resolveSessionMfaTicket(): string
    {
        $ticket = $this->session?->get('mfa_ticket');

        return is_string($ticket) ? $ticket : '';
    }

    /** @return list<string> */
    private function resolveSessionMfaMethods(): array
    {
        $methods = $this->session?->get('mfa_methods');
        if (!is_array($methods) || $methods === []) {
            return ['totp'];
        }

        return array_values(array_filter(array_map('strval', $methods), static fn(string $m): bool => $m !== ''));
    }

    /** @param array<string, string>|null $prefs @return array<string, mixed> */
    private function buildGuestUiVars(?ServerRequestInterface $request = null, ?array $prefs = null): array
    {
        return $this->sessionEstablisher->buildGuestUiVars(
            $this->twig,
            $this->ssoProviderRepository,
            $this->shellTemplateResolver,
            $request,
            $prefs
        );
    }

    /** @return array{theme: string, theme_mode: string, ui_mode: string, font_size: string, locale: string} */
    private function resolveSessionGuestPrefs(?ServerRequestInterface $request): array
    {
        return UiPreferencesContract::resolveGuestPreferences(
            $request,
            $this->session,
            UiModeResolver::resolve($request, $this->session),
            $this->sessionEstablisher->resolveAllowedLocales($this->twig),
        );
    }
}
