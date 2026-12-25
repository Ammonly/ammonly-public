<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Mfa\{
    ProfileMfaPolicyCheckerInterface, WebAuthn\WebAuthnCeremonyServiceInterface,
    WebAuthn\WebAuthnCredentialRepositoryInterface
};
use App\Core\Security\Password\PasswordTimingEqualizer;
use App\Core\Session\Domain\Model\SessionAuthMethod;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Security\Application\Service\AccountLockoutManager;
use App\Modules\User\Application\{
    DTO\LoginRequestDto, Service\PasswordResetServiceInterface, Service\UserMfaDeviceServiceInterface
};
use App\Modules\User\Domain\{
    Model\AuthAttemptLog, Model\AuthFailureReason, Model\User,
    Repository\PasswordHashUpgradableRepositoryInterface, Repository\UserRepositoryInterface,
    Security\PasswordVerifierInterface
};
use App\Shared\Infrastructure\{Http\ApiResponseTrait, Validation\RequestValidationService};
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Yiisoft\Session\SessionInterface;

/**
 * Authentication REST API Controller (`/api/v1/auth/*`).
 */
final readonly class AuthApiController
{
    use ApiResponseTrait;

    private const string SYSTEM_USERNAME = 'system';
    private const string ERROR_INVALID_CREDENTIALS = 'Invalid login credentials';

    private RequestValidationService $validationService;
    private AuthMfaTicketManager $mfaTicketManager;
    private AuthUserContextResolver $userContextResolver;
    private AuthPasswordResetDelegate $passwordResetDelegate;
    private AuthMfaDelegate $mfaDelegate;
    private AuthSessionStatusDelegate $sessionStatusDelegate;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private UserRepositoryInterface $userRepository,
        ?RequestValidationService $validationService = null,
        private ?UserMfaDeviceServiceInterface $mfaService = null,
        private ?PasswordResetServiceInterface $passwordResetService = null,
        ?AuthMfaTicketManager $mfaTicketManager = null,
        ?AuthUserContextResolver $userContextResolver = null,
        private ?AccountLockoutManager $lockoutManager = null,
        private ?SessionInterface $session = null,
        private ?ProfileMfaPolicyCheckerInterface $profileMfaChecker = null,
        private ?WebAuthnCredentialRepositoryInterface $webAuthnRepository = null,
        private ?WebAuthnCeremonyServiceInterface $webAuthnCeremonyService = null,
        private ?PasswordVerifierInterface $passwordHasher = null
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->mfaTicketManager = $mfaTicketManager ?? new AuthMfaTicketManager();
        $this->userContextResolver = $userContextResolver ?? new AuthUserContextResolver();
        $this->passwordResetDelegate = new AuthPasswordResetDelegate(
            $this->responseFactory, $this->userContextResolver, $this->validationService
        );
        $this->mfaDelegate = new AuthMfaDelegate(
            $this->responseFactory, $this->mfaTicketManager, $this->mfaService, $this->userRepository,
            $this->userContextResolver, $this->validationService, $this->lockoutManager,
            $this->webAuthnCeremonyService, null, $this->session
        );
        $this->sessionStatusDelegate = new AuthSessionStatusDelegate(
            $this->responseFactory, $this->userContextResolver, $this->session
        );
    }

    /** Handles API login request. */
    public function login(ServerRequestInterface $request): ResponseInterface
    {
        $valResult = $this->validationService->validateRequest($request, LoginRequestDto::class);
        if (!$valResult->isValid) {
            $msg = $valResult->getFirstError() ?? 'Login input cannot be empty';
            return $this->jsonError($this->responseFactory, $msg, 400);
        }

        /** @var LoginRequestDto $dto */
        $dto = $valResult->dto;
        $ip = $this->userContextResolver->resolveClientIp($request);

        if ($this->lockoutManager !== null && $this->lockoutManager->isIpBlocked($ip)) {
            $this->logFailedAuth($request, $dto->email, null, AuthFailureReason::BLOCKED_IP);
            $err = 'Too many failed login attempts from this IP address. Please try again later.';
            return $this->jsonError($this->responseFactory, $err, 429);
        }

        return $this->authenticateAndDispatch($request, $dto, $ip);
    }

    private function authenticateAndDispatch(
        ServerRequestInterface $request, LoginRequestDto $dto, string $ip
    ): ResponseInterface {
        $normalizedInput = strtolower(trim($dto->email));
        $isSystem = $normalizedInput === self::SYSTEM_USERNAME || $normalizedInput === 'system@localhost.invalid';
        $user = (!$isSystem && $dto->email !== '')
            ? ($this->userRepository->findByEmail($dto->email)
                ?? $this->userRepository->findByUsernameOrEmail($dto->email))
            : null;

        $activeLockout = $this->lockoutManager?->checkActiveLockout($dto->email, $user?->getId());
        if ($activeLockout !== null) {
            $this->logFailedAuth($request, $dto->email, $user, AuthFailureReason::BLOCKED_ACCOUNT);
            return $this->buildJsonResponse($this->responseFactory, [
                'status' => false, 'success' => false, 'locked' => true,
                'remaining_seconds' => $activeLockout->getRemainingSeconds(),
                'locked_until' => $activeLockout->getLockedUntil()?->format(DATE_ATOM),
                'allow_self_unlock' => $this->lockoutManager->isSelfUnlockAllowed(),
                'reset_password_url' => '/forgot-password',
                'message' => 'Account is temporarily locked due to multiple failed login attempts. '
                    . 'You can unlock it by resetting your password.',
            ], 423);
        }

        if ($isSystem) {
            $this->verifyDummyPassword($dto->password);
            $reason = AuthFailureReason::BLOCKED_ACCOUNT;
        } else {
            $reason = $this->determineFailureReason($dto->password, $user);
        }

        if ($reason !== null || $user === null) {
            $this->logFailedAuth($request, $dto->email, $user, $reason ?? AuthFailureReason::INVALID_LOGIN);
            $this->lockoutManager?->recordFailedAttemptAndEvaluate(
                $dto->email, $ip, $request->getHeaderLine('User-Agent'), $user?->getId()
            );
            return $this->jsonError($this->responseFactory, self::ERROR_INVALID_CREDENTIALS, 401);
        }

        return $this->processAuthenticatedUser($request, $user, $dto->email);
    }

    private function logFailedAuth(
        ServerRequestInterface $request, string $loginInput, ?User $user, AuthFailureReason $reason
    ): void {
        $userId = ($reason !== AuthFailureReason::INVALID_LOGIN && $user !== null) ? $user->getId() : null;
        $this->logAuthAttemptRecord($request, $loginInput, $userId, false, $reason->value);
    }

    private function logAuthAttemptRecord(
        ServerRequestInterface $request, string $loginInput, ?int $userId, bool $status,
        int $failureReason, string $eventType = 'login',
    ): int {
        $tier = $this->resolveTier($request);
        $userAgent = (string) ($request->getHeaderLine('User-Agent') ?: 'API-Client');
        $sid = $this->session?->getId() ?? '';
        $sessMethod = $this->session?->get('auth_method');
        $authMethod = ($eventType === 'logout' ? SessionAuthMethod::normalize($sessMethod, true)
            : SessionAuthMethod::PasswordLogin)->value;

        return $this->userRepository->logAuthAttempt(new AuthAttemptLog(
            userId: $userId, status: $status, failureReason: $failureReason,
            ipAddress: $this->userContextResolver->resolveClientIp($request),
            userAgent: substr(strip_tags($userAgent), 0, 512),
            httpProtocol: $this->userContextResolver->formatHttpProtocol($request->getServerParams()),
            requestId: $request->getHeaderLine('X-Request-ID') ?: null,
            loginIdentifier: $loginInput !== '' ? $loginInput : null,
            userType: $this->userContextResolver->canonicalUserType($tier),
            actorTierId: $tier->tierId(), eventType: $eventType, authMethod: $authMethod,
            acceptLanguage: $request->getHeaderLine('Accept-Language') ?: null,
            sessionHash: $sid !== '' ? hash('sha256', $sid) : null
        ));
    }

    /** Resolves SHA-256 session password fingerprint for server-side web session establishment without JSON leak. */
    public function resolveUserPasswordFingerprint(int $userId, string $fallbackLogin = ''): ?string
    {
        $user = $userId > 0 ? $this->userRepository->findById($userId) : null;
        if ($user === null && $fallbackLogin !== '') {
            $user = $this->userRepository->findByEmail($fallbackLogin)
                ?? $this->userRepository->findByUsernameOrEmail($fallbackLogin);
        }
        $hash = $user?->getPasswordHash() ?? '';

        return $hash !== '' ? hash('sha256', $hash) : null;
    }

    private function processAuthenticatedUser(
        ServerRequestInterface $request, User $user, string $loginInput
    ): ResponseInterface {
        $userId = (int) $user->getId();
        $tier = $this->resolveTier($request);
        $methods = $this->resolveEnrolledMfaMethods($user);
        if ($methods === null) {
            $err = 'Multi-factor authentication verification is temporarily unavailable.';
            return $this->jsonError($this->responseFactory, $err, 503);
        }

        if ($methods !== []) {
            $this->session?->remove('mfa_pending_auth_method');
            return $this->buildJsonResponse($this->responseFactory, [
                'status' => true, 'success' => true, 'mfa_required' => true,
                'mfa_ticket' => $this->mfaTicketManager->generateMfaTicket($userId, $tier->tierId()),
                'mfa_methods' => $methods, 'message' => 'Two-factor authentication (MFA) required.',
                'data' => ['user_id' => $userId, 'username' => $user->getUsername(), 'mfa_methods' => $methods],
            ], 200);
        }

        $authLogId = $this->logAuthAttemptRecord(
            $request, $loginInput, $userId, true, AuthFailureReason::SUCCESS->value
        );
        $mfaEnrollmentRequired = $this->profileMfaChecker !== null
            && $this->profileMfaChecker->isMfaRequiredForProfile($user->getProfileId());
        $payload = $this->buildAuthPayload($user, $authLogId, $tier);
        $responseBody = [
            'status' => true, 'success' => true,
            'mfa_enrollment_required' => $mfaEnrollmentRequired, 'message' => 'Authentication successful',
        ];
        if ($mfaEnrollmentRequired) {
            $enrollmentUrl = $this->resolveMfaEnrollmentUrl($tier, $request);
            $this->session?->set('mfa_enrollment_required', true);
            $payload['mfa_enrollment_required'] = true;
            $payload['mfa_enrollment_url'] = $enrollmentUrl;
            $responseBody['mfa_enrollment_url'] = $enrollmentUrl;
        }
        $responseBody['data'] = $payload;

        return $this->buildJsonResponse($this->responseFactory, $responseBody, 200);
    }

    /** @return list<string>|null Returns null when MFA factor state cannot be verified (fail-close `#220`). */
    private function resolveEnrolledMfaMethods(User $user): ?array
    {
        $userId = (int) $user->getId();
        if ($user->isMfaEnabled() && $this->mfaService === null && $this->webAuthnRepository === null) {
            return null;
        }
        try {
            $methods = [];
            if ($this->mfaService !== null && $this->mfaService->hasActiveMfa($userId)) {
                $methods[] = 'totp';
            }
            if ($this->webAuthnRepository !== null && $this->webAuthnRepository->hasActiveCredentials($userId)) {
                $methods[] = 'webauthn';
            }

            return ($user->isMfaEnabled() && $methods === []) ? null : $methods;
        } catch (\Exception $e) {
            error_log('[AuthApiController] MFA factor lookup failed (fail-close): ' . $e->getMessage());
            return null;
        }
    }

    private function resolveTier(ServerRequestInterface $request): AppTier
    { return $this->userContextResolver->resolveTier($request); }

    private function resolveMfaEnrollmentUrl(AppTier $tier, ServerRequestInterface $request): string
    {
        $baseAttr = $request->getAttribute('base_path');
        $basePath = is_string($baseAttr)
            ? rtrim($baseAttr, '/')
            : rtrim($tier->baseUri($request->getUri()->getHost()), '/');
        return $basePath . '/profile?mfa_setup=1';
    }

    public function mfaVerify(ServerRequestInterface $request): ResponseInterface
    { return $this->mfaDelegate->verify($request); }

    public function forgotPassword(ServerRequestInterface $request): ResponseInterface
    { return $this->passwordResetDelegate->forgotPassword($request, $this->passwordResetService); }

    public function resetPassword(ServerRequestInterface $request): ResponseInterface
    { return $this->passwordResetDelegate->resetPassword($request, $this->passwordResetService); }

    public function sessionStatus(ServerRequestInterface $request): ResponseInterface
    { return $this->sessionStatusDelegate->status($request); }

    public function sessionKeepalive(ServerRequestInterface $request): ResponseInterface
    { return $this->sessionStatusDelegate->keepalive($request); }

    /** Handles API logout request, records logout audit telemetry, and destroys server-side session state. */
    public function logout(?ServerRequestInterface $request = null): ResponseInterface
    {
        if ($this->session !== null) {
            $uid = (int) ($this->session->get('user_id') ?? 0);
            $userArr = $this->session->get('user');
            $username = is_array($userArr) ? (string) ($userArr['username'] ?? '') : '';
            if ($uid > 0 && $request !== null) {
                $this->logAuthAttemptRecord(
                    $request, $username, $uid, true, AuthFailureReason::LOGOUT->value, 'logout'
                );
            }
            $this->session->remove('user_id');
            $this->session->remove('user');
            $this->session->clear();
            $this->session->destroy();
        }

        return $this->buildJsonResponse($this->responseFactory, [
            'status' => true, 'success' => true, 'message' => 'Logout successful', 'data' => null,
        ], 200)->withHeader('Clear-Site-Data', '"storage"');
    }

    /** Handles authenticated user profile info retrieval via API. */
    public function me(ServerRequestInterface $request): ResponseInterface
    {
        $userId = $this->resolveAuthUserId($request);
        if ($userId <= 0) {
            return $this->jsonError($this->responseFactory, 'Unauthenticated', 401);
        }

        $user = $this->userRepository->findById($userId);
        if ($user === null || strtolower($user->getUsername()) === self::SYSTEM_USERNAME || !$user->isActive()) {
            return $this->jsonError($this->responseFactory, 'User account is inactive or not found.', 401);
        }

        $tier = $this->resolveTier($request);

        return $this->buildJsonResponse($this->responseFactory, [
            'status' => true, 'success' => true,
            'message' => 'Profile retrieved successfully', 'data' => $this->buildAuthPayload($user, 0, $tier),
        ], 200);
    }

    private function resolveAuthUserId(ServerRequestInterface $request): int
    {
        $userAttr = $request->getAttribute('user');
        if (is_array($userAttr) && !empty($userAttr['id']) && is_numeric($userAttr['id'])) {
            return (int) $userAttr['id'];
        }

        $attrId = $request->getAttribute('user_id') ?? $request->getAttribute('actor_user_id');
        $sessionId = ($this->session !== null && $this->session->has('user_id'))
            ? $this->session->get('user_id')
            : null;

        $candidate = is_numeric($attrId) && (int) $attrId > 0 ? (int) $attrId : (int) ($sessionId ?? 0);
        return max(0, $candidate);
    }

    /** @return array<string, mixed> */
    private function buildAuthPayload(User $user, int $authLogId = 0, ?AppTier $tier = null): array
    {
        $resolvedTier = $tier ?? (defined('AMMONLY_APP_PROFILE')
            ? AppTier::fromProfile((string) AMMONLY_APP_PROFILE)
            : AppTier::panel());
        $payload = [
            'user_id' => (int) $user->getId(), 'username' => $user->getUsername(), 'email' => $user->getEmail(),
            'is_superuser' => $user->isSuperuser(), 'locale' => $user->getLocale(), 'status' => $user->getStatus(),
            'profile_id' => $user->getProfileId(), 'is_user_user' => !$resolvedTier->isControlPlane(),
            'user_tier' => $resolvedTier->value,
        ];
        if ($authLogId > 0) {
            $payload['auth_log_id'] = $authLogId;
        }

        return $payload;
    }

    private function determineFailureReason(string $password, ?User $user): ?AuthFailureReason
    {
        if ($user === null) {
            $this->verifyDummyPassword($password);
            return AuthFailureReason::INVALID_LOGIN;
        }
        if (
            strtolower($user->getUsername()) === self::SYSTEM_USERNAME
            || !$user->isActive()
            || !$user->allowsLocalPasswordLogin()
        ) {
            $this->verifyDummyPassword($password);
            return AuthFailureReason::BLOCKED_ACCOUNT;
        }

        $verified = $user->verifyPassword($password, $this->passwordHasher);
        if (
            $verified
            && $this->passwordHasher === null
            && $this->userRepository instanceof PasswordHashUpgradableRepositoryInterface
            && (int) $user->getId() > 0
            && PasswordTimingEqualizer::needsRehash($user->getPasswordHash())
        ) {
            $this->userRepository->upgradePasswordHash((int) $user->getId(), PasswordTimingEqualizer::hash($password));
        }

        return $verified ? null : AuthFailureReason::INVALID_PASSWORD;
    }

    private function verifyDummyPassword(string $password): void
    {
        if ($this->passwordHasher !== null) {
            $this->passwordHasher->validate($password, PasswordTimingEqualizer::ARGON2ID_DIGEST);
            return;
        }
        PasswordTimingEqualizer::equalize($password, PasswordTimingEqualizer::ARGON2ID_DIGEST);
    }
}
