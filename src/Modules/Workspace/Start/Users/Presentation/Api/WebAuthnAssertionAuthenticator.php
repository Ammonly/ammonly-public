<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Csrf\YiiSessionCsrfTokenManager;
use App\Core\Security\Mfa\MfaTicketIssuerInterface;
use App\Core\Security\Mfa\MfaTicketService;
use App\Core\Security\Mfa\WebAuthn\WebAuthnCeremonyServiceInterface;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Core\Security\StepUp\ReAuthenticationServiceInterface;
use App\Core\Session\Domain\Model\SessionAuthMethod;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountLockoutManager;
use App\Modules\Workspace\Start\Users\Application\DTO\WebAuthnAuthVerifyDto;
use App\Modules\Workspace\Start\Users\Application\Service\UserIdentityAccountService;
use App\Modules\Workspace\Start\Users\Application\Service\WebAuthnCredentialManagementService;
use App\Modules\Workspace\Start\Users\Domain\Model\AuthAttemptLog;
use App\Modules\Workspace\Start\Users\Domain\Model\AuthFailureReason;
use App\Modules\Workspace\Start\Users\Domain\Model\User;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use App\Modules\Workspace\Start\Users\Presentation\Web\Identity;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Coordinates FIDO2/WebAuthn assertion verification, SSO-only enforcement, atomic MFA ticket claims,
 * lockout evaluation, tier-accurate audit logging, and HTTP session establishment.
 */
final readonly class WebAuthnAssertionAuthenticator
{
    use ApiResponseTrait;

    private const string SYSTEM_USERNAME = 'system';

    private UserRepositoryInterface $userRepository;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private WebAuthnCeremonyServiceInterface $ceremonyService,
        UserRepositoryInterface|UserIdentityAccountService|WebAuthnCredentialManagementService $userRepository,
        private CurrentUser $currentUser,
        private AuthUserContextResolver $contextResolver,
        private ?MfaTicketIssuerInterface $ticketIssuer = null,
        private ?SessionInterface $session = null,
        private ?ReAuthenticationServiceInterface $reAuthService = null,
        private ?AccountLockoutManager $lockoutManager = null
    ) {
        if ($userRepository instanceof WebAuthnCredentialManagementService) {
            $this->userRepository = $userRepository->userRepository();
        } elseif ($userRepository instanceof UserIdentityAccountService) {
            $this->userRepository = $userRepository->userRepository();
        } else {
            $this->userRepository = $userRepository;
        }
    }

    public function authenticate(
        ServerRequestInterface $request,
        WebAuthnAuthVerifyDto $dto,
        string $rpId,
        AppTier $tier
    ): ResponseInterface {
        $tierId = $tier->tierId();
        $ip = $this->contextResolver->resolveClientIp($request);
        $cleanUa = substr(strip_tags((string) ($request->getHeaderLine('User-Agent') ?: 'WebAuthn')), 0, 512);

        if ($this->lockoutManager !== null && $this->lockoutManager->isIpBlocked($ip)) {
            $this->logAttempt(
                $request,
                $tier,
                null,
                false,
                AuthFailureReason::BLOCKED_IP,
                [$ip, $cleanUa],
                $dto->credentialId
            );
            $msg = 'Too many failed login attempts from this IP address. Please try again later.';
            return $this->jsonError($this->responseFactory, $msg, 429);
        }

        [$expectedUserId, $ticketUser, $ticketError] = $this->resolveTicketPrecondition(
            $request,
            $dto,
            $tier,
            $ip,
            $cleanUa
        );
        if ($ticketError !== null) {
            return $ticketError;
        }

        $verifiedUserId = $this->ceremonyService->verifyAuthentication(
            rpId: $rpId,
            tierId: $tierId,
            credentialId: $dto->credentialId,
            clientDataJsonB64: $dto->clientDataJson,
            authenticatorDataB64: $dto->authenticatorData,
            signatureB64: $dto->signature,
            expectedUserId: $expectedUserId
        );

        return $verifiedUserId === null
            ? $this->handleFailedAssertion($request, $dto, $tier, $expectedUserId, $ticketUser, $ip, $cleanUa)
            : $this->completeVerifiedAssertion($request, $dto, $tier, $verifiedUserId, $expectedUserId, $ip, $cleanUa);
    }

    /** @return array{0: ?int, 1: ?User, 2: ?ResponseInterface} */
    private function resolveTicketPrecondition(
        ServerRequestInterface $request,
        WebAuthnAuthVerifyDto $dto,
        AppTier $tier,
        string $ip,
        string $cleanUa
    ): array {
        if ($dto->mfaTicket === '') {
            return [null, null, null];
        }
        $expectedUserId = $this->ticketIssuer?->validateMfaTicket($dto->mfaTicket, $tier->tierId());
        if ($expectedUserId === null) {
            return [null, null, $this->jsonError($this->responseFactory, 'MFA ticket expired or invalid.', 401)];
        }
        $ticketUser = $this->userRepository->findById($expectedUserId);
        $lockedRes = $ticketUser !== null
            ? $this->checkActiveLockout($request, $ticketUser, $tier, $ip, $cleanUa, $dto->mfaTicket)
            : null;

        return [$expectedUserId, $ticketUser, $lockedRes];
    }

    private function completeVerifiedAssertion(
        ServerRequestInterface $request,
        WebAuthnAuthVerifyDto $dto,
        AppTier $tier,
        int $verifiedUserId,
        ?int $expectedUserId,
        string $ip,
        string $cleanUa
    ): ResponseInterface {
        $user = $this->userRepository->findById($verifiedUserId);
        $preError = ($user !== null && $expectedUserId === null)
            ? $this->checkActiveLockout($request, $user, $tier, $ip, $cleanUa, null)
            : null;
        $preError ??= $this->checkAccountEligibility($request, $user, $tier, $verifiedUserId, $ip, $cleanUa);
        if ($preError !== null) {
            return $preError;
        }

        if (
            $dto->mfaTicket !== ''
            && !$this->claimMfaTicketAtomically($dto->mfaTicket, $tier->tierId(), $verifiedUserId)
        ) {
            return $this->jsonError($this->responseFactory, 'MFA ticket expired or invalid.', 401);
        }

        /** @var User $user */
        $authLogId = $this->logAttempt(
            $request,
            $tier,
            $verifiedUserId,
            true,
            AuthFailureReason::SUCCESS,
            [$ip, $cleanUa],
            $user->getUsername()
        );
        $this->establishSession($user, $tier, $authLogId);
        $baseAttr = $request->getAttribute('base_path');
        $basePath = is_string($baseAttr)
            ? rtrim($baseAttr, '/')
            : rtrim($tier->baseUri($request->getUri()->getHost()), '/');

        return $this->buildJsonResponse($this->responseFactory, [
            'status' => true, 'success' => true, 'message' => 'WebAuthn authentication completed successfully.',
            'data' => [
                'user_id' => $verifiedUserId, 'username' => $user->getUsername(), 'email' => $user->getEmail(),
                'is_superuser' => $user->isSuperuser(), 'locale' => $user->getLocale(), 'status' => $user->getStatus(),
                'profile_id' => $user->getProfileId(), 'auth_log_id' => $authLogId,
                'is_user_user' => !$tier->isControlPlane(), 'user_tier' => $tier->value,
                'redirect_url' => $tier->hasCapability('cms') ? ($basePath . '/account') : ($basePath . '/dashboard'),
            ],
        ]);
    }

    private function checkAccountEligibility(
        ServerRequestInterface $request,
        ?User $user,
        AppTier $tier,
        int $verifiedUserId,
        string $ip,
        string $cleanUa
    ): ?ResponseInterface {
        if ($user === null || strtolower($user->getUsername()) === self::SYSTEM_USERNAME || !$user->isActive()) {
            $id = $user?->getUsername() ?? (string) $verifiedUserId;
            $this->logAttempt(
                $request,
                $tier,
                $user?->getId(),
                false,
                AuthFailureReason::BLOCKED_ACCOUNT,
                [$ip, $cleanUa],
                $id
            );
            return $this->jsonError($this->responseFactory, 'User account is inactive.', 401);
        }
        if (!$user->allowsLocalPasswordLogin()) {
            $this->logAttempt(
                $request,
                $tier,
                $user->getId(),
                false,
                AuthFailureReason::BLOCKED_ACCOUNT,
                [$ip, $cleanUa],
                $user->getUsername()
            );
            return $this->jsonError($this->responseFactory, 'Passkey login is disabled for SSO-only accounts.', 401);
        }

        return null;
    }

    private function claimMfaTicketAtomically(string $ticket, int $tierId, int $expectedUserId): bool
    {
        if ($this->ticketIssuer === null) {
            return false;
        }
        if ($this->ticketIssuer instanceof MfaTicketService || $this->ticketIssuer instanceof AuthMfaTicketManager) {
            return $this->ticketIssuer->validateAndConsumeMfaTicket($ticket, $tierId) === $expectedUserId;
        }

        $this->ticketIssuer->consumeMfaTicket($ticket);

        return true;
    }

    public function checkLockoutForUserId(
        ServerRequestInterface $request,
        int $userId,
        string $ip
    ): ?ResponseInterface {
        $user = $this->lockoutManager !== null ? $this->userRepository->findById($userId) : null;
        if ($this->lockoutManager === null || $user === null) {
            return null;
        }
        $ua = substr(strip_tags((string) ($request->getHeaderLine('User-Agent') ?: 'WebAuthn')), 0, 512);
        $active = $this->lockoutManager->checkActiveLockout($user->getUsername(), $userId);

        return $active !== null ? $this->buildLockoutResponse($active) : null;
    }

    private function checkActiveLockout(
        ServerRequestInterface $request,
        User $user,
        AppTier $tier,
        string $ip,
        string $cleanUa,
        ?string $mfaTicket
    ): ?ResponseInterface {
        if ($this->lockoutManager === null) {
            return null;
        }
        $userId = (int) $user->getId();
        $activeLockout = $this->lockoutManager->checkActiveLockout($user->getUsername(), $userId);
        if ($activeLockout === null) {
            return null;
        }
        if ($mfaTicket !== null && $mfaTicket !== '') {
            $this->ticketIssuer?->consumeMfaTicket($mfaTicket);
        }
        $this->logAttempt(
            $request,
            $tier,
            $userId,
            false,
            AuthFailureReason::BLOCKED_ACCOUNT,
            [$ip, $cleanUa],
            $user->getUsername()
        );

        return $this->buildLockoutResponse($activeLockout);
    }

    private function buildLockoutResponse(object $activeLockout): ResponseInterface
    {
        return $this->buildJsonResponse($this->responseFactory, [
            'status' => false, 'success' => false, 'locked' => true,
            'remaining_seconds' => $activeLockout->getRemainingSeconds(),
            'locked_until' => $activeLockout->getLockedUntil()?->format(DATE_ATOM),
            'allow_self_unlock' => $this->lockoutManager?->isSelfUnlockAllowed() ?? false,
            'reset_password_url' => '/forgot-password',
            'message' => 'Account is temporarily locked due to multiple failed login attempts.',
        ], 423);
    }

    private function handleFailedAssertion(
        ServerRequestInterface $request,
        WebAuthnAuthVerifyDto $dto,
        AppTier $tier,
        ?int $expectedUserId,
        ?User $ticketUser,
        string $ip,
        string $cleanUa
    ): ResponseInterface {
        if ($dto->mfaTicket !== '' && $expectedUserId !== null) {
            $identifier = $ticketUser?->getUsername() ?? (string) $expectedUserId;
            $this->logAttempt(
                $request,
                $tier,
                $expectedUserId,
                false, AuthFailureReason::INVALID_MFA, [$ip, $cleanUa], $identifier
            );
            $lockout = $this->lockoutManager?->recordFailedMfaAttemptAndEvaluate(
                $identifier, $ip, $cleanUa, $expectedUserId
            );
            if ($lockout !== null) {
                $this->ticketIssuer?->consumeMfaTicket($dto->mfaTicket);
            }
        } else {
            $this->logAttempt(
                $request, $tier, null, false, AuthFailureReason::INVALID_LOGIN, [$ip, $cleanUa], $dto->credentialId
            );
            $this->lockoutManager?->recordFailedAttemptAndEvaluate($dto->credentialId, $ip, $cleanUa, null);
        }

        return $this->jsonError($this->responseFactory, 'WebAuthn passkey verification failed.', 401);
    }

    private function establishSession(User $user, AppTier $tier, int $authLogId): void
    {
        $userId = (int) $user->getId();
        if ($this->session !== null) {
            $this->session->regenerateId();
            $this->session->set(YiiSessionCsrfTokenManager::SESSION_CSRF_KEY, bin2hex(random_bytes(32)));
            $this->session->set('user_id', $userId);
            $this->session->set('user', [
                'id' => $userId, 'username' => $user->getUsername(), 'email' => $user->getEmail(),
                'is_superuser' => $user->isSuperuser(), 'status' => $user->getStatus(),
                'special_access' => $user->getSpecialAccess(), 'is_active' => $user->isActive(),
                'profile_id' => $user->getProfileId(), 'is_user_user' => !$tier->isControlPlane(),
                'user_tier' => $tier->value,
            ]);
            $this->session->set('last_activity', time());
            $this->session->set(ReAuthenticationService::SESSION_AUTH_TIME_KEY, time());
            $this->session->set('auth_tier_id', $tier->tierId());
            $this->session->set('auth_tier_name', $tier->value);
            $this->session->set('auth_tier_prefix', $tier->prefix());
            $this->session->set('auth_method', SessionAuthMethod::WebAuthn->value);
            $this->session->set('is_mfa_verified', true);
            if ($authLogId > 0) {
                $this->session->set('auth_log_id', $authLogId);
            }
            $passwordHash = $user->getPasswordHash();
            if ($passwordHash !== '') {
                $this->session->set('password_fingerprint', hash('sha256', $passwordHash));
            } else {
                $this->session->remove('password_fingerprint');
            }
            $this->session->remove('mfa_ticket');
            $this->session->remove('mfa_methods');
            $this->session->remove('mfa_pending_auth_method');
            $this->session->remove('mfa_enrollment_required');
            $this->reAuthService?->markFreshAuth($this->session);
        }

        $this->currentUser->login(new Identity($userId, $user->getLocale()));
    }

    /** @param array{0: string, 1: string} $clientMeta */
    private function logAttempt(
        ServerRequestInterface $request,
        AppTier $tier,
        ?int $userId,
        bool $status,
        AuthFailureReason $reason,
        array $clientMeta,
        string $identifier
    ): int {
        return $this->userRepository->logAuthAttempt(new AuthAttemptLog(
            userId: $userId, status: $status, failureReason: $reason->value,
            ipAddress: $clientMeta[0], userAgent: $clientMeta[1],
            httpProtocol: $this->contextResolver->formatHttpProtocol($request->getServerParams()),
            requestId: $request->getHeaderLine('X-Request-ID') ?: null,
            loginIdentifier: $identifier, userType: $this->contextResolver->canonicalUserType($tier),
            actorTierId: $tier->tierId(), eventType: 'webauthn_login',
            authMethod: SessionAuthMethod::WebAuthn->value,
            mfaUsed: $status, acceptLanguage: $request->getHeaderLine('Accept-Language') ?: null
        ));
    }
}
