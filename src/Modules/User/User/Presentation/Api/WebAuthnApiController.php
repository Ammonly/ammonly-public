<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Mfa\MfaTicketIssuerInterface;
use App\Core\Security\Mfa\ProfileMfaPolicyCheckerInterface;
use App\Core\Security\Mfa\WebAuthn\WebAuthnCeremonyServiceInterface;
use App\Core\Security\Mfa\WebAuthn\WebAuthnCredentialRepositoryInterface;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Core\Security\StepUp\ReAuthenticationServiceInterface;
use App\Modules\Security\Application\Service\AccountLockoutManager;
use App\Modules\User\Application\DTO\MfaDeviceEnrollRequestDto;
use App\Modules\User\Application\DTO\MfaDeviceRevokeRequestDto;
use App\Modules\User\Application\DTO\MfaRecoveryRegenerateRequestDto;
use App\Modules\User\Application\DTO\WebAuthnAuthOptionsDto;
use App\Modules\User\Application\DTO\WebAuthnAuthVerifyDto;
use App\Modules\User\Application\DTO\WebAuthnRegisterVerifyDto;
use App\Modules\User\Application\Service\ImpersonationSessionManager;
use App\Modules\User\Application\Service\UserMfaDeviceService;
use App\Modules\User\Application\Service\UserMfaDeviceServiceInterface;
use App\Modules\User\Domain\Repository\UserRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * REST API controller for FIDO2 / WebAuthn passkey registration, management, and assertion login.
 */
final readonly class WebAuthnApiController
{
    use ApiResponseTrait;

    private const string ERROR_UNAUTHORIZED = 'Unauthorized access';
    private const string ERROR_IMPERSONATION_FORBIDDEN =
        'Passkey settings cannot be modified while impersonating another user.';

    private RequestValidationService $validationService;
    private AuthUserContextResolver $contextResolver;
    private TrustedDomainService $trustedDomainService;
    private WebAuthnAssertionAuthenticator $assertionAuthenticator;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private WebAuthnCeremonyServiceInterface $ceremonyService,
        private WebAuthnCredentialRepositoryInterface $credentialRepository,
        private UserRepositoryInterface $userRepository,
        private CurrentUser $currentUser,
        private ?MfaTicketIssuerInterface $ticketIssuer = null,
        private ?SessionInterface $session = null,
        private ?ReAuthenticationServiceInterface $reAuthService = null,
        ?RequestValidationService $validationService = null,
        ?AuthUserContextResolver $contextResolver = null,
        private ?AccountLockoutManager $lockoutManager = null,
        ?TrustedDomainService $trustedDomainService = null,
        private ?ProfileMfaPolicyCheckerInterface $profileMfaChecker = null,
        private ?UserMfaDeviceServiceInterface $mfaService = null
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->contextResolver = $contextResolver ?? new AuthUserContextResolver();
        $this->trustedDomainService = $trustedDomainService ?? new TrustedDomainService();
        $this->assertionAuthenticator = new WebAuthnAssertionAuthenticator(
            $this->responseFactory,
            $this->ceremonyService,
            $this->userRepository,
            $this->currentUser,
            $this->contextResolver,
            $this->ticketIssuer,
            $this->session,
            $this->reAuthService,
            $this->lockoutManager
        );
    }

    public function listCredentials(ServerRequestInterface $request): ResponseInterface
    {
        $userId = $this->resolveCurrentUserId($request);
        if ($userId === null) {
            return $this->jsonError($this->responseFactory, self::ERROR_UNAUTHORIZED, 401);
        }

        $items = array_map(static fn(array $c): array => [
            'id' => (int) ($c['id'] ?? 0), 'device_name' => (string) ($c['device_name'] ?? 'Security Key'),
            'algorithm' => (int) ($c['algorithm'] ?? -7), 'transports' => $c['transports'] ?? [],
            'created_at' => (string) ($c['created_at'] ?? ''), 'last_used_at' => $c['last_used_at'] ?? null,
        ], $this->credentialRepository->findActiveByUser($userId));

        return $this->buildJsonResponse($this->responseFactory, [
            'status' => true, 'success' => true, 'data' => ['credentials' => $items],
        ]);
    }

    public function registerOptions(ServerRequestInterface $request): ResponseInterface
    {
        $actor = $this->requireDirectAuthenticatedUser($request);
        if ($actor instanceof ResponseInterface) {
            return $actor;
        }
        $val = $this->validationService->validateRequest($request, MfaDeviceEnrollRequestDto::class);
        if (!$val->isValid() || !$val->dto instanceof MfaDeviceEnrollRequestDto) {
            $msg = $val->getFirstError() ?? 'Invalid WebAuthn registration options payload.';
            return $this->jsonError($this->responseFactory, $msg, 422);
        }

        return $this->buildRegistrationOptionsResponse($request, $actor, $val->dto);
    }

    public function registerVerify(ServerRequestInterface $request): ResponseInterface
    {
        $actor = $this->requireDirectAuthenticatedUser($request);
        if ($actor instanceof ResponseInterface) {
            return $actor;
        }
        $val = $this->validationService->validateRequest($request, WebAuthnRegisterVerifyDto::class);
        if (!$val->isValid()) {
            return $this->jsonError($this->responseFactory, $val->getFirstError() ?? 'Invalid WebAuthn payload.', 400);
        }

        /** @var WebAuthnRegisterVerifyDto $dto */
        $dto = $val->getDto();

        return $this->executeRegistrationVerification($request, $actor, $dto);
    }

    public function revokeCredential(ServerRequestInterface $request, ?int $credentialId = null): ResponseInterface
    {
        $actor = $this->requireDirectAuthenticatedUser($request);
        if ($actor instanceof ResponseInterface) {
            return $actor;
        }

        return ($credentialId !== null && $credentialId > 0)
            ? $this->revokeCredentialByRouteId($request, $actor, $credentialId)
            : $this->revokeCredentialByPayload($request, $actor);
    }

    public function authOptions(ServerRequestInterface $request): ResponseInterface
    {
        $ip = $this->contextResolver->resolveClientIp($request);
        if ($this->lockoutManager !== null && $this->lockoutManager->isIpBlocked($ip)) {
            $msg = 'Too many failed login attempts from this IP address. Please try again later.';
            return $this->jsonError($this->responseFactory, $msg, 429);
        }
        $val = $this->validationService->validateRequest($request, WebAuthnAuthOptionsDto::class);
        if (!$val->isValid() || !$val->dto instanceof WebAuthnAuthOptionsDto) {
            $msg = $val->getFirstError() ?? 'Invalid WebAuthn authentication options payload.';
            return $this->jsonError($this->responseFactory, $msg, 422);
        }

        return $this->buildAuthOptionsResponse($request, $val->dto->mfaTicket, $ip);
    }

    private function buildRegistrationOptionsResponse(
        ServerRequestInterface $request,
        int $userId,
        MfaDeviceEnrollRequestDto $dto
    ): ResponseInterface {
        if (!$this->verifyStepUp($request, $userId, $dto->password, $dto->mfaCode)) {
            return $this->jsonError($this->responseFactory, 'Re-authentication required to register a passkey.', 403);
        }
        $user = $this->userRepository->findById($userId);
        $username = $user?->getEmail() ?? ('user-' . $userId);
        $options = $this->ceremonyService->createRegistrationOptions(
            $userId,
            $username,
            $user?->getUsername() ?? $username,
            $this->contextResolver->resolveTrustedRpId($request, $this->trustedDomainService),
            $this->contextResolver->resolveTier($request)->tierId()
        );

        return $this->buildJsonResponse($this->responseFactory, [
            'status' => true, 'success' => true, 'data' => $options,
        ]);
    }

    private function revokeCredentialByRouteId(
        ServerRequestInterface $request,
        int $userId,
        int $credentialId
    ): ResponseInterface {
        $stepUpVal = $this->validationService->validateRequest($request, MfaRecoveryRegenerateRequestDto::class);
        if (!$stepUpVal->isValid() || !$stepUpVal->dto instanceof MfaRecoveryRegenerateRequestDto) {
            $msg = $stepUpVal->getFirstError() ?? 'Invalid revocation payload.';
            return $this->jsonError($this->responseFactory, $msg, 422);
        }

        return $this->executeCredentialRevocation(
            $request, $userId, $credentialId, $stepUpVal->dto->password, $stepUpVal->dto->mfaCode
        );
    }

    private function revokeCredentialByPayload(ServerRequestInterface $request, int $userId): ResponseInterface
    {
        $val = $this->validationService->validateRequest($request, MfaDeviceRevokeRequestDto::class);
        if (!$val->isValid() || !$val->dto instanceof MfaDeviceRevokeRequestDto) {
            return $this->jsonError($this->responseFactory, $val->getFirstError() ?? 'Invalid credential ID.', 400);
        }

        return $this->executeCredentialRevocation(
            $request, $userId, $val->dto->getDeviceId(), $val->dto->password, $val->dto->mfaCode
        );
    }

    private function buildAuthOptionsResponse(
        ServerRequestInterface $request,
        string $ticket,
        string $ip
    ): ResponseInterface {
        $tierId = $this->contextResolver->resolveTier($request)->tierId();
        [$userId, $preconditionError] = $this->resolveAuthOptionsUser($request, $ticket, $tierId, $ip);
        if ($preconditionError !== null) {
            return $preconditionError;
        }
        $options = $this->ceremonyService->createAuthenticationOptions(
            $userId,
            $this->contextResolver->resolveTrustedRpId($request, $this->trustedDomainService),
            $tierId,
            $ticket !== '' ? $ticket : null,
            true
        );
        if ($userId === null) {
            $options['allowCredentials'] = [];
        }

        return $this->buildJsonResponse($this->responseFactory, [
            'status' => true, 'success' => true, 'data' => $options,
        ]);
    }

    private function requireDirectAuthenticatedUser(ServerRequestInterface $request): int|ResponseInterface
    {
        $userId = $this->resolveCurrentUserId($request);
        if ($userId === null) {
            return $this->jsonError($this->responseFactory, self::ERROR_UNAUTHORIZED, 401);
        }

        return $this->isImpersonating()
            ? $this->jsonError($this->responseFactory, self::ERROR_IMPERSONATION_FORBIDDEN, 403)
            : $userId;
    }

    public function authVerify(ServerRequestInterface $request): ResponseInterface
    {
        $val = $this->validationService->validateRequest($request, WebAuthnAuthVerifyDto::class);
        if (!$val->isValid()) {
            return $this->jsonError($this->responseFactory, $val->getFirstError() ?? 'Invalid assertion payload.', 400);
        }

        /** @var WebAuthnAuthVerifyDto $dto */
        $dto = $val->getDto();

        return $this->assertionAuthenticator->authenticate(
            $request,
            $dto,
            $this->contextResolver->resolveTrustedRpId($request, $this->trustedDomainService),
            $this->contextResolver->resolveTier($request)
        );
    }

    private function executeRegistrationVerification(
        ServerRequestInterface $request,
        int $userId,
        WebAuthnRegisterVerifyDto $dto
    ): ResponseInterface {
        if (!$this->verifyStepUp($request, $userId, $dto->password, $dto->mfaCode)) {
            return $this->jsonError($this->responseFactory, 'Re-authentication required to confirm passkey.', 403);
        }
        $result = $this->ceremonyService->verifyRegistration(
            userId: $userId,
            rpId: $this->contextResolver->resolveTrustedRpId($request, $this->trustedDomainService),
            tierId: $this->contextResolver->resolveTier($request)->tierId(),
            deviceName: $dto->deviceName,
            clientDataJsonB64: $dto->clientDataJson,
            attestationObjectB64: $dto->attestationObject,
            transports: $dto->transports
        );
        if (!($result['success'] ?? false)) {
            return $this->jsonError($this->responseFactory, $result['message'], 400);
        }
        if ($this->mfaService instanceof UserMfaDeviceService) {
            $this->mfaService->syncUserMfaStatus($userId);
        }
        $this->session?->remove('mfa_enrollment_required');

        return $this->buildJsonResponse($this->responseFactory, [
            'status' => true, 'success' => true, 'message' => $result['message'],
            'data' => ['credential_id' => $result['credential_id'] ?? 0],
        ]);
    }

    private function executeCredentialRevocation(
        ServerRequestInterface $request, int $userId, int $credentialId, string $password, string $mfaCode
    ): ResponseInterface {
        if (!$this->verifyStepUp($request, $userId, $password, $mfaCode)) {
            return $this->jsonError($this->responseFactory, 'Re-authentication required to revoke passkey.', 403);
        }
        if (!$this->credentialRepository->revokeCredential($userId, $credentialId)) {
            return $this->jsonError($this->responseFactory, 'Passkey credential not found.', 400);
        }
        $payload = ['status' => true, 'success' => true, 'message' => 'Passkey credential has been revoked.'];
        if ($this->syncStatusAndEvaluateMandatoryPolicy($userId)) {
            $payload['mfa_enrollment_required'] = true;
        }

        return $this->buildJsonResponse($this->responseFactory, $payload);
    }

    private function syncStatusAndEvaluateMandatoryPolicy(int $userId): bool
    {
        $hasRemainingFactor = $this->mfaService instanceof UserMfaDeviceService
            ? $this->mfaService->syncUserMfaStatus($userId)
            : ($this->credentialRepository->hasActiveCredentials($userId)
                || ($this->mfaService !== null && $this->mfaService->hasActiveMfa($userId)));
        $user = (!$hasRemainingFactor && $this->profileMfaChecker !== null)
            ? $this->userRepository->findById($userId)
            : null;
        if (
            $hasRemainingFactor
            || $this->profileMfaChecker === null
            || !$this->profileMfaChecker->isMfaRequiredForProfile($user?->getProfileId())
        ) {
            return false;
        }
        $this->session?->set('mfa_enrollment_required', true);

        return true;
    }

    /** @return array{0: ?int, 1: ?ResponseInterface} */
    private function resolveAuthOptionsUser(
        ServerRequestInterface $request,
        string $ticket,
        int $tierId,
        string $ip
    ): array {
        if ($ticket !== '') {
            $userId = $this->ticketIssuer?->validateMfaTicket($ticket, $tierId);
            if ($userId === null) {
                return [null, $this->jsonError($this->responseFactory, 'Invalid or expired MFA ticket.', 401)];
            }

            return [$userId, $this->assertionAuthenticator->checkLockoutForUserId($request, $userId, $ip)];
        }

        return [$this->resolveCurrentUserId($request), null];
    }

    private function isImpersonating(): bool
    {
        return $this->session !== null
            && $this->session->get(ImpersonationSessionManager::SESSION_IMPERSONATOR) !== null;
    }

    private function verifyStepUp(ServerRequestInterface $request, int $userId, string $pw, string $code): bool
    {
        if ($this->reAuthService === null || $this->session === null || $this->isImpersonating()) {
            return false;
        }
        if ($pw !== '' || $code !== '') {
            $p = $pw !== '' ? $pw : null;
            $c = $code !== '' ? $code : null;
            return $this->reAuthService instanceof ReAuthenticationService
                ? $this->reAuthService->verifyStepUpForRequest($userId, $this->session, $request, $p, $c)
                : $this->reAuthService->verifyStepUp($userId, $this->session, $p, $c);
        }

        return $this->reAuthService->hasFreshAuth($this->session);
    }

    private function resolveCurrentUserId(ServerRequestInterface $request): ?int
    {
        $id = !$this->currentUser->isGuest() ? $this->currentUser->getIdentity()->getId() : null;
        if ($id !== null && is_numeric($id) && (int) $id > 0) {
            return (int) $id;
        }
        $attrId = $request->getAttribute('user_id');

        return is_numeric($attrId) && (int) $attrId > 0 ? (int) $attrId : null;
    }
}
