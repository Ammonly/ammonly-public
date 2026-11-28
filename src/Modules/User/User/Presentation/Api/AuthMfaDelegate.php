<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Mfa\WebAuthn\WebAuthnCeremonyServiceInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Security\Application\Service\AccountLockoutManager;
use App\Modules\User\Application\DTO\MfaVerifyRequestDto;
use App\Modules\User\Application\DTO\WebAuthnAuthVerifyDto;
use App\Modules\User\Application\Service\UserMfaDeviceServiceInterface;
use App\Modules\User\Domain\Model\AuthAttemptLog;
use App\Modules\User\Domain\Model\AuthFailureReason;
use App\Modules\User\Domain\Model\User;
use App\Modules\User\Domain\Repository\UserRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Delegate handling multi-factor authentication (MFA) verification operations (TOTP, recovery codes, and WebAuthn).
 *
 * Enforces atomic single-use MFA ticket consumption, TrustedDomainService rpId validation,
 * tier-accurate audit logging, and centralized DTO validation.
 *
 * @package App\Modules\User\Presentation\Api
 */
final readonly class AuthMfaDelegate
{
    use ApiResponseTrait;

    private RequestValidationService $validationService;
    private TrustedDomainService $trustedDomainService;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private AuthMfaTicketManager $mfaTicketManager,
        private ?UserMfaDeviceServiceInterface $mfaService,
        private UserRepositoryInterface $userRepository,
        private AuthUserContextResolver $userContextResolver,
        ?RequestValidationService $validationService = null,
        private ?AccountLockoutManager $lockoutManager = null,
        private ?WebAuthnCeremonyServiceInterface $webAuthnCeremonyService = null,
        ?TrustedDomainService $trustedDomainService = null
    ) {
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
        $userOrError = $this->validateAndResolveMfaUser($dto->mfaTicket, $dto->code, $request, $tier, null);

        return $this->consumeTicketAndComplete($request, $dto->mfaTicket, $tier, $userOrError, 'password');
    }

    private function verifyWebAuthnMfa(ServerRequestInterface $request, WebAuthnAuthVerifyDto $dto): ResponseInterface
    {
        if ($dto->mfaTicket === '') {
            return $this->jsonError($this->responseFactory, 'Missing MFA ticket or verification code.', 400);
        }

        $tier = $this->userContextResolver->resolveTier($request);
        $userOrError = $this->validateAndResolveMfaUser($dto->mfaTicket, '', $request, $tier, $dto);

        return $this->consumeTicketAndComplete($request, $dto->mfaTicket, $tier, $userOrError, 'webauthn');
    }

    private function consumeTicketAndComplete(
        ServerRequestInterface $request,
        string $ticket,
        AppTier $tier,
        User|ResponseInterface $userOrError,
        string $authMethod = 'password',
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

        return $this->completeMfaAuthentication($request, $userOrError, $tier, $authMethod);
    }

    private function validateAndResolveMfaUser(
        string $ticket,
        string $code,
        ServerRequestInterface $request,
        AppTier $tier,
        ?WebAuthnAuthVerifyDto $webAuthnDto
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
            : $this->verifyFactorAndActiveUser(
                $request,
                $user,
                $tier,
                $webAuthnDto,
                [
                    'ticket'     => $ticket,
                    'code'       => $code,
                    'user_id'    => $userId,
                    'tier_id'    => $tierId,
                    'identifier' => $identifier,
                    'ip'         => $ip,
                ]
            );
    }

    /**
     * @param array{ticket: string, code: string, user_id: int, tier_id: int, identifier: string, ip: string} $ctx
     */
    private function verifyFactorAndActiveUser(
        ServerRequestInterface $request,
        ?User $user,
        AppTier $tier,
        ?WebAuthnAuthVerifyDto $webAuthnDto,
        array $ctx
    ): User|ResponseInterface {
        $factorVerified = $webAuthnDto !== null
            ? $this->verifyWebAuthnFactor($request, $webAuthnDto, $ctx['user_id'], $ctx['tier_id'])
            : ($this->mfaService !== null && $this->mfaService->verifyUserMfa($ctx['user_id'], $ctx['code']));

        if (!$factorVerified) {
            return $this->handleFailedMfaVerification(
                $request,
                $ctx['ticket'],
                $ctx['user_id'],
                $tier,
                $ctx['identifier'],
                $ctx['ip']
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

        $activeLockout = $this->lockoutManager?->checkAndExtendActiveLockout(
            loginIdentifier: $identifier,
            ipAddress:       $ip,
            userAgent:       $cleanUa,
            knownUserId:     $userId
        );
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

    private function completeMfaAuthentication(
        ServerRequestInterface $request,
        User $user,
        AppTier $tier,
        string $authMethod = 'password',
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
                'is_user_user'    => !$tier->isPanel(),
                'user_tier'       => $tier->value,
            ],
        ], 200);
    }
}
