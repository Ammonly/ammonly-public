<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Mfa\ProfileMfaPolicyCheckerInterface;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Core\Security\StepUp\ReAuthenticationServiceInterface;
use App\Modules\User\Application\DTO\MfaDeviceConfirmRequestDto;
use App\Modules\User\Application\DTO\MfaDeviceEnrollRequestDto;
use App\Modules\User\Application\DTO\MfaDeviceRevokeRequestDto;
use App\Modules\User\Application\DTO\MfaRecoveryRegenerateRequestDto;
use App\Modules\User\Application\Service\ImpersonationSessionManager;
use App\Modules\User\Application\Service\UserMfaDeviceService;
use App\Modules\User\Application\Service\UserMfaDeviceServiceInterface;
use App\Modules\User\Domain\Repository\UserRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * MFA Device Management REST API Controller.
 *
 * Blocks all MFA mutations during impersonation, enforces centralized DTO validation,
 * step-up re-authentication, and mandatory profile MFA re-evaluation upon revocation.
 *
 * @package App\Modules\User\Presentation\Api
 */
final readonly class MfaApiController
{
    use ApiResponseTrait;

    private const string ERROR_UNAUTHORIZED = 'Unauthorized access';
    private const string ERROR_IMPERSONATION_FORBIDDEN =
        'MFA settings cannot be modified while impersonating another user.';
    private const string SESSION_PENDING_SECRET_PREFIX = '_mfa_pending_secret_';

    private RequestValidationService $validationService;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private UserMfaDeviceServiceInterface $mfaService,
        private CurrentUser $currentUser,
        private ?SessionInterface $session = null,
        private ?ReAuthenticationServiceInterface $reAuthService = null,
        ?RequestValidationService $validationService = null,
        private ?ProfileMfaPolicyCheckerInterface $profileMfaChecker = null,
        private ?UserRepositoryInterface $userRepository = null
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /**
     * Lists registered MFA devices for currently authenticated user.
     */
    public function listDevices(ServerRequestInterface $request): ResponseInterface
    {
        $userId = $this->resolveCurrentUserId($request);
        if ($userId === null) {
            return $this->jsonError($this->responseFactory, self::ERROR_UNAUTHORIZED, 401);
        }

        $devices = $this->mfaService->getUserDevices($userId);

        return $this->buildJsonResponse($this->responseFactory, [
            'status'  => true,
            'success' => true,
            'data'    => [
                'has_active_mfa' => $this->mfaService->hasActiveMfa($userId),
                'devices'        => $devices,
            ],
        ]);
    }

    /** Starts enrollment for new authenticator device. */
    public function enrollDevice(ServerRequestInterface $request): ResponseInterface
    {
        $actor = $this->requireDirectAuthenticatedUser($request);
        if ($actor instanceof ResponseInterface) {
            return $actor;
        }

        $validation = $this->validationService->validateRequest($request, MfaDeviceEnrollRequestDto::class);
        if (!$validation->isValid() || !$validation->dto instanceof MfaDeviceEnrollRequestDto) {
            return $this->jsonError(
                $this->responseFactory,
                $validation->getFirstError() ?? 'Invalid MFA enrollment payload.',
                422
            );
        }

        return $this->executeEnrollDevice($request, $actor, $validation->dto);
    }

    private function executeEnrollDevice(
        ServerRequestInterface $request, int $userId, MfaDeviceEnrollRequestDto $dto
    ): ResponseInterface {
        if (!$this->verifyStepUpAuth($request, $userId, $dto->password, $dto->mfaCode)) {
            $err = 'Re-authentication required: provide valid password to enroll MFA device.';
            return $this->jsonError($this->responseFactory, $err, 403);
        }

        $sessionData = $this->mfaService->startEnrollment($userId, $dto->deviceName);
        if ($this->session !== null && isset($sessionData['secret']) && is_string($sessionData['secret'])) {
            $this->session->set(self::SESSION_PENDING_SECRET_PREFIX . $userId, $sessionData['secret']);
        }

        return $this->buildJsonResponse($this->responseFactory, [
            'status' => true, 'success' => true, 'data' => $sessionData,
        ]);
    }

    /** Confirms and persists new MFA device after verifying first TOTP code. */
    public function confirmDevice(ServerRequestInterface $request): ResponseInterface
    {
        $actor = $this->requireDirectAuthenticatedUser($request);
        if ($actor instanceof ResponseInterface) {
            return $actor;
        }

        $validation = $this->validationService->validateRequest($request, MfaDeviceConfirmRequestDto::class);
        if (!$validation->isValid()) {
            $msg = $validation->getFirstError() ?? 'Missing required verification parameters.';
            return $this->jsonError($this->responseFactory, $msg, 400);
        }

        /** @var MfaDeviceConfirmRequestDto $dto */
        $dto = $validation->getDto();

        return !$this->verifyStepUpAuth($request, $actor, $dto->password, $dto->mfaCode)
            ? $this->jsonError(
                $this->responseFactory,
                'Re-authentication required: provide valid password to confirm MFA device.',
                403
            )
            : $this->validateEnrollmentSessionAndConfirm($actor, $dto);
    }

    /** Revokes specified MFA device and re-evaluates mandatory profile MFA policy. */
    public function revokeDevice(ServerRequestInterface $request): ResponseInterface
    {
        $actor = $this->requireDirectAuthenticatedUser($request);
        if ($actor instanceof ResponseInterface) {
            return $actor;
        }

        $validation = $this->validationService->validateRequest($request, MfaDeviceRevokeRequestDto::class);
        if (!$validation->isValid()) {
            $msg = $validation->getFirstError() ?? 'Invalid device identifier.';
            return $this->jsonError($this->responseFactory, $msg, 400);
        }

        /** @var MfaDeviceRevokeRequestDto $dto */
        $dto = $validation->getDto();

        return !$this->verifyStepUpAuth($request, $actor, $dto->password, $dto->mfaCode)
            ? $this->jsonError(
                $this->responseFactory,
                'Re-authentication required: provide valid password to revoke MFA device.',
                403
            )
            : $this->executeRevocation($actor, $dto->getDeviceId());
    }

    /** Sets specified MFA device as primary default authenticator. */
    public function setDefaultDevice(ServerRequestInterface $request): ResponseInterface
    {
        $actor = $this->requireDirectAuthenticatedUser($request);
        if ($actor instanceof ResponseInterface) {
            return $actor;
        }

        $validation = $this->validationService->validateRequest($request, MfaDeviceRevokeRequestDto::class);
        if (!$validation->isValid()) {
            return $this->jsonError($this->responseFactory, 'Failed to set default device.', 400);
        }

        /** @var MfaDeviceRevokeRequestDto $dto */
        $dto = $validation->getDto();

        return $this->executeSetDefaultDevice($request, $actor, $dto);
    }

    /** Regenerates single-use emergency recovery codes after step-up verification. */
    public function regenerateRecoveryCodes(ServerRequestInterface $request): ResponseInterface
    {
        $actor = $this->requireDirectAuthenticatedUser($request);
        if ($actor instanceof ResponseInterface) {
            return $actor;
        }

        $validation = $this->validationService->validateRequest($request, MfaRecoveryRegenerateRequestDto::class);
        if (!$validation->isValid() || !$validation->dto instanceof MfaRecoveryRegenerateRequestDto) {
            return $this->jsonError(
                $this->responseFactory,
                $validation->getFirstError() ?? 'Invalid recovery code regeneration payload.',
                422
            );
        }

        return $this->executeRegenerateRecoveryCodes($request, $actor, $validation->dto);
    }

    private function executeRegenerateRecoveryCodes(
        ServerRequestInterface $request, int $userId, MfaRecoveryRegenerateRequestDto $dto
    ): ResponseInterface {
        if (!$this->verifyStepUpAuth($request, $userId, $dto->password, $dto->mfaCode)) {
            return $this->jsonError(
                $this->responseFactory,
                'Re-authentication required: provide valid password or MFA code to regenerate recovery codes.',
                403
            );
        }

        $codes = $this->mfaService->regenerateRecoveryCodes($userId);

        return $codes === []
            ? $this->jsonError(
                $this->responseFactory,
                'Active MFA authenticator is required before regenerating recovery codes.',
                400
            )
            : $this->buildJsonResponse($this->responseFactory, [
                'status'  => true,
                'success' => true,
                'message' => 'Emergency recovery codes have been regenerated.',
                'data'    => ['recovery_codes' => $codes],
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

    private function validateEnrollmentSessionAndConfirm(
        int $userId,
        MfaDeviceConfirmRequestDto $dto
    ): ResponseInterface {
        if ($this->session !== null) {
            $pendingKey = self::SESSION_PENDING_SECRET_PREFIX . $userId;
            $boundSecret = $this->session->get($pendingKey);
            if (!is_string($boundSecret) || $boundSecret === '' || !hash_equals($boundSecret, $dto->secret)) {
                return $this->jsonError(
                    $this->responseFactory,
                    'MFA enrollment session expired or secret mismatch. Please restart enrollment.',
                    400
                );
            }
        }

        $result = $this->mfaService->confirmEnrollment($userId, $dto->deviceName, $dto->secret, $dto->code);
        if (!($result['success'] ?? false)) {
            $errorMsg = (string) ($result['message'] ?? 'Invalid TOTP verification code.');
            return $this->jsonError($this->responseFactory, $errorMsg, 400);
        }

        $this->session?->remove(self::SESSION_PENDING_SECRET_PREFIX . $userId);
        $this->session?->remove('mfa_enrollment_required');

        return $this->buildJsonResponse($this->responseFactory, [
            'status'  => true,
            'success' => true,
            'message' => 'Device has been successfully registered.',
            'data'    => [
                'recovery_codes' => $result['recovery_codes'] ?? null,
            ],
        ]);
    }

    private function executeRevocation(int $userId, int $deviceId): ResponseInterface
    {
        if ($deviceId <= 0) {
            return $this->jsonError($this->responseFactory, 'Invalid device identifier.', 400);
        }

        $success = $this->mfaService->revokeDevice($userId, $deviceId);
        if (!$success) {
            return $this->jsonError($this->responseFactory, 'Failed to revoke MFA token.', 400);
        }

        $enrollmentRequired = $this->enforceMandatoryMfaPolicyAfterRevocation($userId);
        $payload = [
            'status'  => true,
            'success' => true,
            'message' => 'MFA token has been successfully revoked.',
        ];
        if ($enrollmentRequired) {
            $payload['mfa_enrollment_required'] = true;
        }

        return $this->buildJsonResponse($this->responseFactory, $payload);
    }

    private function enforceMandatoryMfaPolicyAfterRevocation(int $userId): bool
    {
        $hasAnyFactor = $this->mfaService instanceof UserMfaDeviceService
            ? $this->mfaService->hasAnyActiveMfaFactor($userId)
            : $this->mfaService->hasActiveMfa($userId);
        if (
            $this->profileMfaChecker === null
            || $hasAnyFactor
            || !$this->profileMfaChecker->isMfaRequiredForProfile($this->resolveUserProfileId($userId))
        ) {
            return false;
        }

        $this->session?->set('mfa_enrollment_required', true);

        return true;
    }

    private function resolveUserProfileId(int $userId): ?int
    {
        $user = $this->userRepository?->findById($userId);
        if ($user !== null) {
            return $user->getProfileId();
        }
        $sessionUser = $this->session?->get('user');

        return is_array($sessionUser) && isset($sessionUser['profile_id']) && is_numeric($sessionUser['profile_id'])
            ? (int) $sessionUser['profile_id']
            : null;
    }

    private function executeSetDefaultDevice(
        ServerRequestInterface $request, int $userId, MfaDeviceRevokeRequestDto $dto
    ): ResponseInterface {
        if (!$this->verifyStepUpAuth($request, $userId, $dto->password, $dto->mfaCode)) {
            return $this->jsonError(
                $this->responseFactory,
                'Re-authentication required: provide valid password to change default MFA device.',
                403
            );
        }

        $deviceId = $dto->getDeviceId();
        if ($deviceId <= 0 || !$this->mfaService->setDefaultDevice($userId, $deviceId)) {
            return $this->jsonError($this->responseFactory, 'Failed to set default device.', 400);
        }

        return $this->buildJsonResponse($this->responseFactory, [
            'status' => true, 'success' => true, 'message' => 'Device has been set as default.',
        ]);
    }

    private function isImpersonating(): bool
    {
        return $this->session !== null
            && $this->session->get(ImpersonationSessionManager::SESSION_IMPERSONATOR) !== null;
    }

    private function verifyStepUpAuth(
        ServerRequestInterface $req, int $userId, string $pw = '', string $code = ''
    ): bool {
        if ($this->reAuthService === null || $this->session === null || $this->isImpersonating()) {
            return false;
        }
        if ($pw !== '' || $code !== '') {
            $p = $pw !== '' ? $pw : null;
            $c = $code !== '' ? $code : null;
            return $this->reAuthService instanceof ReAuthenticationService
                ? $this->reAuthService->verifyStepUpForRequest($userId, $this->session, $req, $p, $c)
                : $this->reAuthService->verifyStepUp($userId, $this->session, $p, $c);
        }

        return $this->reAuthService->hasFreshAuth($this->session);
    }

    private function resolveCurrentUserId(ServerRequestInterface $request): ?int
    {
        if (!$this->currentUser->isGuest()) {
            $id = $this->currentUser->getIdentity()->getId();
            if ($id !== null && is_numeric($id) && (int) $id > 0) {
                return (int) $id;
            }
        }
        $attrId = $request->getAttribute('user_id');

        return is_numeric($attrId) && (int) $attrId > 0 ? (int) $attrId : null;
    }
}
