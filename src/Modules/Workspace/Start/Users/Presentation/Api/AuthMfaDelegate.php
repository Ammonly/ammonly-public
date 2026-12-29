<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Csrf\YiiSessionCsrfTokenManager;
use App\Core\Security\Mfa\WebAuthn\WebAuthnCeremonyServiceInterface;
use App\Core\Session\Domain\Model\SessionAuthMethod;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountLockoutManager;
use App\Modules\Workspace\Start\Users\Application\DTO\MfaVerifyRequestDto;
use App\Modules\Workspace\Start\Users\Application\DTO\WebAuthnAuthVerifyDto;
use App\Modules\Workspace\Start\Users\Application\Service\UserIdentityAccountService;
use App\Modules\Workspace\Start\Users\Application\Service\UserMfaDeviceService;
use App\Modules\Workspace\Start\Users\Application\Service\UserMfaDeviceServiceInterface;
use App\Modules\Workspace\Start\Users\Domain\Model\AuthAttemptLog;
use App\Modules\Workspace\Start\Users\Domain\Model\AuthFailureReason;
use App\Modules\Workspace\Start\Users\Domain\Model\User;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Delegate handling multi-factor authentication (MFA) verification operations (TOTP, recovery codes, and WebAuthn).
 *
 * Enforces atomic single-use MFA ticket consumption, TrustedDomainService rpId validation,
 * tier-accurate audit logging, and centralized DTO validation.
 *
 * @package App\Modules\Workspace\Start\Users\Presentation\Api
 */
final readonly class AuthMfaDelegate
{
    use ApiResponseTrait;

    private RequestValidationService $validationService;
    private TrustedDomainService $trustedDomainService;

    private UserRepositoryInterface $userRepository;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private AuthMfaTicketManager $mfaTicketManager,
        private ?UserMfaDeviceServiceInterface $mfaService,
        UserRepositoryInterface|UserIdentityAccountService $userRepository,
        private AuthUserContextResolver $userContextResolver,
        ?RequestValidationService $validationService = null,
        private ?AccountLockoutManager $lockoutManager = null,
        private ?WebAuthnCeremonyServiceInterface $webAuthnCeremonyService = null,
        ?TrustedDomainService $trustedDomainService = null,
        private ?SessionInterface $session = null
    ) {
        $this->userRepository = $userRepository instanceof UserIdentityAccountService
            ? $userRepository->userRepository()
            : $userRepository;
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->trustedDomainService = $trustedDomainService ?? new TrustedDomainService();
    }

    public function verify(ServerRequestInterface $request): ResponseInterface
    {
        $webAuthnVal = $this->validationService->validateRequest($request, WebAuthnAuthVerifyDto::class);
        if ($webAuthnVal->dto instanceof WebAuthnAuthVerifyDto && $webAuthnVal->dto->credentialId !== '') {
            return $webAuthnVal->isValid()
                ? $this->verifyWebAuthnMfa($request, $webAuthnVal->dto)
                : $this->jsonError(
                    $this->responseFactory,
                    $webAuthnVal->getFirstError() ?? 'Invalid WebAuthn MFA assertion payload.',
                    400
                );
        }

        $validation = $this->validationService->validateRequest($request, MfaVerifyRequestDto::class);
        if (!$validation->isValid()) {
            $msg = $validation->getFirstError() ?? 'Missing MFA ticket or verification code.';
            return $this->jsonError($this->responseFactory, $msg, 400);
        }

        /** @var MfaVerifyRequestDto $dto */
        $dto = $validation->getDto();
        $tier = $this->userContextResolver->resolveTier($request);
        $matchedFactor = null;
        $userOrError = $this->validateAndResolveMfaUser(
            $dto->mfaTicket, $dto->code, $request, $tier, null, $matchedFactor
        );
        $resolvedMethod = $matchedFactor === SessionAuthMethod::RecoveryCode
            ? SessionAuthMethod::RecoveryCode
            : ($this->resolvePendingSsoAuthMethod() ?? SessionAuthMethod::PasswordLogin);

        return $this->consumeTicketAndComplete($request, $dto->mfaTicket, $tier, $userOrError, $resolvedMethod->value);
    }

    private function verifyWebAuthnMfa(ServerRequestInterface $request, WebAuthnAuthVerifyDto $dto): ResponseInterface
    {
        if ($dto->mfaTicket === '') {
            return $this->jsonError($this->responseFactory, 'Missing MFA ticket or verification code.', 400);
        }

        $tier = $this->userContextResolver->resolveTier($request);
        $userOrError = $this->validateAndResolveMfaUser($dto->mfaTicket, '', $request, $tier, $dto);
        $resolvedMethod = $this->resolvePendingSsoAuthMethod() ?? SessionAuthMethod::WebAuthn;

        return $this->consumeTicketAndComplete($request, $dto->mfaTicket, $tier, $userOrError, $resolvedMethod->value);
    }

    private function consumeTicketAndComplete(
        ServerRequestInterface $request,
        string $ticket,
        AppTier $tier,
        User|ResponseInterface $userOrError,
        string $authMethod = SessionAuthMethod::PasswordLogin->value,
    ): ResponseInterface {
        if ($userOrError instanceof ResponseInterface) {
            return $userOrError;
        }

        $claimedUserId = $this->mfaTicketManager->validateAndConsumeMfaTicket($ticket, $tier->tierId());
        if ($claimedUserId === null || $claimedUserId !== (int) $userOrError->getId()) {
            return $this->jsonError(
                $this->responseFactory,
                'MFA login session expired. Please log in again.',
                401
            );
        }
        $this->session?->remove('mfa_pending_auth_method');
        if ($this->session !== null && $this->session->isActive()) {
            $this->session->set(YiiSessionCsrfTokenManager::SESSION_CSRF_KEY, bin2hex(random_bytes(32)));
        }

        return $this->completeMfaAuthentication($request, $userOrError, $tier, $authMethod);
    }

    private function validateAndResolveMfaUser(
        string $ticket,
        string $code,
        ServerRequestInterface $request,
        AppTier $tier,
        ?WebAuthnAuthVerifyDto $webAuthnDto,
        ?SessionAuthMethod &$matchedFactor = null
    ): User|ResponseInterface {
        $ip = $this->userContextResolver->resolveClientIp($request);
        if ($this->lockoutManager !== null && $this->lockoutManager->isIpBlocked($ip)) {
            return $this->jsonError(
                $this->responseFactory,
                'Too many failed login attempts from this IP address. Please try again later.',
                429
            );
        }

        $tierId = $tier->tierId();
        $userId = $this->mfaTicketManager->validateMfaTicket($ticket, $tierId);
        if ($userId === null) {
            return $this->jsonError(
                $this->responseFactory,
                'MFA login session expired. Please log in again.',
                401
            );
        }

        $user = $this->userRepository->findById($userId);
        $identifier = $user?->getUsername() ?? (string) $userId;
        $lockoutCheck = $user !== null
            ? $this->verifyAccountNotLockedAfterMfa($request, $ticket, $user, $tier, $identifier, $ip)
            : null;

        return $lockoutCheck instanceof ResponseInterface
            ? $lockoutCheck
            : $this->verifyFactorAndActiveUser($request, $user, $tier, $webAuthnDto, [
                'ticket' => $ticket, 'code' => $code, 'user_id' => $userId,
                'tier_id' => $tierId, 'identifier' => $identifier, 'ip' => $ip,
            ], $matchedFactor);
    }

    /**
     * @param array{ticket: string, code: string, user_id: int, tier_id: int, identifier: string, ip: string} $ctx
     */
    private function verifyFactorAndActiveUser(
        ServerRequestInterface $request,
        ?User $user,
        AppTier $tier,
        ?WebAuthnAuthVerifyDto $webAuthnDto,
        array $ctx,
        ?SessionAuthMethod &$matchedFactor = null
    ): User|ResponseInterface {
        if ($webAuthnDto !== null) {
            $factorVerified = $this->verifyWebAuthnFactor($request, $webAuthnDto, $ctx['user_id'], $ctx['tier_id']);
            $matchedFactor = $factorVerified ? SessionAuthMethod::WebAuthn : null;
        } else {
            $matchedFactor = $this->verifyCodeFactor($ctx['user_id'], $ctx['code']);
            $factorVerified = $matchedFactor !== null;
        }

        if (!$factorVerified) {
            return $this->handleFailedMfaVerification(
                $request, $ctx['ticket'], $ctx['user_id'], $tier, $ctx['identifier'], $ctx['ip']
            );
        }

        return ($user === null || !$user->isActive())
            ? $this->jsonError($this->responseFactory, 'User account is inactive.', 401)
            : $user;
    }

    private function verifyWebAuthnFactor(
        ServerRequestInterface $request,
        WebAuthnAuthVerifyDto $dto,
        int $expectedUserId,
        int $tierId
    ): bool {
        if ($this->webAuthnCeremonyService === null) {
            return false;
        }
        $rpId = $this->userContextResolver->resolveTrustedRpId($request, $this->trustedDomainService);

        return $this->webAuthnCeremonyService->verifyAuthentication(
            rpId: $rpId,
            tierId: $tierId,
            credentialId: $dto->credentialId,
            clientDataJsonB64: $dto->clientDataJson,
            authenticatorDataB64: $dto->authenticatorData,
            signatureB64: $dto->signature,
            expectedUserId: $expectedUserId
        ) === $expectedUserId;
    }

    private function verifyAccountNotLockedAfterMfa(
        ServerRequestInterface $request,
        string $ticket,
        User $user,
        AppTier $tier,
        string $identifier,
        string $ip
    ): User|ResponseInterface {
        $userId = (int) $user->getId();
        $rawUa = (string) ($request->getHeaderLine('User-Agent') ?: 'API-Client');
        $cleanUa = substr(strip_tags($rawUa), 0, 512);

        $activeLockout = $this->lockoutManager?->checkActiveLockout($identifier, $userId);
        if ($activeLockout === null) {
            return $user;
        }

        $this->mfaTicketManager->consumeMfaTicket($ticket);
        $this->userRepository->logAuthAttempt(new AuthAttemptLog(
            userId:          $userId,
            status:          false,
            failureReason:   AuthFailureReason::BLOCKED_ACCOUNT->value,
            ipAddress:       $ip,
            userAgent:       $cleanUa,
            httpProtocol:    $this->userContextResolver->formatHttpProtocol($request->getServerParams()),
            requestId:       $request->getHeaderLine('X-Request-ID') ?: null,
            loginIdentifier: $identifier,
            userType:        $this->userContextResolver->canonicalUserType($tier),
            actorTierId:     $tier->tierId()
        ));

        return $this->buildJsonResponse($this->responseFactory, [
            'status'             => false,
            'success'            => false,
            'locked'             => true,
            'remaining_seconds'  => $activeLockout->getRemainingSeconds(),
            'locked_until'       => $activeLockout->getLockedUntil()?->format(DATE_ATOM),
            'allow_self_unlock'  => $this->lockoutManager->isSelfUnlockAllowed(),
            'reset_password_url' => '/forgot-password',
            'message'            => 'Account is temporarily locked due to multiple failed login attempts. '
                . 'You can unlock it by resetting your password.',
        ], 423);
    }

    private function handleFailedMfaVerification(
        ServerRequestInterface $request,
        string $ticket,
        int $userId,
        AppTier $tier,
        string $identifier,
        string $ip
    ): ResponseInterface {
        $rawUa = (string) ($request->getHeaderLine('User-Agent') ?: 'API-Client');
        $cleanUa = substr(strip_tags($rawUa), 0, 512);

        $this->userRepository->logAuthAttempt(new AuthAttemptLog(
            userId:          $userId,
            status:          false,
            failureReason:   AuthFailureReason::INVALID_MFA->value,
            ipAddress:       $ip,
            userAgent:       $cleanUa,
            httpProtocol:    $this->userContextResolver->formatHttpProtocol($request->getServerParams()),
            requestId:       $request->getHeaderLine('X-Request-ID') ?: null,
            loginIdentifier: $identifier,
            userType:        $this->userContextResolver->canonicalUserType($tier),
            actorTierId:     $tier->tierId(),
            eventType:       'mfa_verify',
            mfaUsed:         true
        ));

        $lockout = $this->lockoutManager?->recordFailedMfaAttemptAndEvaluate(
            $identifier,
            $ip,
            $cleanUa,
            $userId
        );

        if ($lockout !== null) {
            $this->mfaTicketManager->consumeMfaTicket($ticket);
        }

        return $this->jsonError($this->responseFactory, 'Invalid MFA verification code.', 401);
    }

    private function verifyCodeFactor(int $userId, string $code): ?SessionAuthMethod
    {
        if ($this->mfaService instanceof UserMfaDeviceService) {
            return $this->mfaService->verifyUserMfaFactor($userId, $code);
        }
        if ($this->mfaService === null || !$this->mfaService->verifyUserMfa($userId, $code)) {
            return null;
        }

        return preg_match('/^\d{6,8}$/', trim($code)) === 1
            ? SessionAuthMethod::PasswordLogin
            : SessionAuthMethod::RecoveryCode;
    }

    private function resolvePendingSsoAuthMethod(): ?SessionAuthMethod
    {
        $raw = $this->session?->get('mfa_pending_auth_method');

        return is_string($raw) ? SessionAuthMethod::tryFrom(trim($raw)) : null;
    }

    private function completeMfaAuthentication(
        ServerRequestInterface $request,
        User $user,
        AppTier $tier,
        string $authMethod = SessionAuthMethod::PasswordLogin->value,
    ): ResponseInterface {
        $userId = (int) $user->getId();
        $userAgent = (string) ($request->getHeaderLine('User-Agent') ?: 'API-Client');
        $authLogId = $this->userRepository->logAuthAttempt(new AuthAttemptLog(
            userId:          $userId,
            status:          true,
            failureReason:   AuthFailureReason::SUCCESS->value,
            ipAddress:       $this->userContextResolver->resolveClientIp($request),
            userAgent:       substr(strip_tags($userAgent), 0, 512),
            httpProtocol:    $this->userContextResolver->formatHttpProtocol($request->getServerParams()),
            requestId:       $request->getHeaderLine('X-Request-ID') ?: null,
            loginIdentifier: $user->getUsername(),
            userType:        $this->userContextResolver->canonicalUserType($tier),
            actorTierId:     $tier->tierId(),
            eventType:       'login',
            authMethod:      $authMethod,
            mfaUsed:         true,
            acceptLanguage:  $request->getHeaderLine('Accept-Language') ?: null
        ));

        return $this->buildJsonResponse($this->responseFactory, [
            'status'  => true,
            'success' => true,
            'message' => 'MFA authentication completed successfully.',
            'data'    => [
                'user_id'         => $userId,
                'username'        => $user->getUsername(),
                'email'           => $user->getEmail(),
                'is_superuser'    => $user->isSuperuser(),
                'locale'          => $user->getLocale(),
                'status'          => $user->getStatus(),
                'profile_id'      => $user->getProfileId(),
                'auth_log_id'     => $authLogId,
                'auth_method'     => $authMethod,
                'is_mfa_verified' => true,
                'is_user_user'    => !$tier->isControlPlane(),
                'user_tier'       => $tier->value,
            ],
        ], 200);
    }
}
