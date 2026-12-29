<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Mfa\MfaTotpService;
use App\Core\Security\Mfa\MfaTotpServiceInterface;
use App\Core\Security\Mfa\QrCodeSvgRenderer;
use App\Core\Security\Mfa\QrCodeSvgRendererInterface;
use App\Core\Security\Mfa\WebAuthn\WebAuthnCredentialRepositoryInterface;
use App\Core\Session\Domain\Model\SessionAuthMethod;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserMfaDeviceRepositoryInterface;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserMfaDeviceRepository;
use PDO;

/**
 * Enterprise User MFA Device Management Application Service.
 *
 * Delegates all SQL persistence and transactional locking to UserMfaDeviceRepositoryInterface.
 *
 * @package App\Modules\Workspace\Start\Users\Application\Service
 */
final readonly class UserMfaDeviceService implements UserMfaDeviceServiceInterface
{
    private MfaTotpServiceInterface $totpService;
    private QrCodeSvgRendererInterface $qrRenderer;
    private UserMfaDeviceRepositoryInterface $deviceRepository;
    private UserMfaRecoveryCodeService $recoveryCodeService;

    public function __construct(
        PDO|UserMfaDeviceRepositoryInterface $storage,
        private UserRepositoryInterface $userRepository,
        ?MfaTotpServiceInterface $totpService = null,
        ?QrCodeSvgRendererInterface $qrRenderer = null,
        ?string $tablePrefix = null,
        ?UserMfaRecoveryCodeService $recoveryCodeService = null,
        ?WebAuthnCredentialRepositoryInterface $webAuthnRepository = null
    ) {
        $this->totpService = $totpService ?? new MfaTotpService();
        $this->qrRenderer = $qrRenderer ?? new QrCodeSvgRenderer();
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();

        if ($storage instanceof UserMfaDeviceRepositoryInterface) {
            $this->deviceRepository = $storage;
            if ($recoveryCodeService === null) {
                throw new \InvalidArgumentException(
                    'UserMfaRecoveryCodeService is required when injecting a custom UserMfaDeviceRepositoryInterface.'
                );
            }
            $this->recoveryCodeService = $recoveryCodeService;
        } else {
            $this->deviceRepository = new SqlUserMfaDeviceRepository($storage, $resolvedPrefix, $webAuthnRepository);
            $this->recoveryCodeService = $recoveryCodeService ?? new UserMfaRecoveryCodeService(
                $storage,
                $this->totpService,
                $resolvedPrefix . 'mod_user_mfa_recovery_codes'
            );
        }
    }

    /** {@inheritdoc} */
    public function hasActiveMfa(int $userId): bool
    {
        return $this->deviceRepository->hasActiveTotpDevice($userId);
    }

    /**
     * Checks whether the user still has any active MFA factor across TOTP devices and WebAuthn passkeys.
     */
    public function hasAnyActiveMfaFactor(int $userId): bool
    {
        return $this->deviceRepository->hasAnyActiveMfaFactor($userId);
    }

    /**
     * Recomputes and persists `is_mfa_enabled` across TOTP and WebAuthn factors.
     */
    public function syncUserMfaStatus(int $userId): bool
    {
        return $this->deviceRepository->syncUserMfaStatus($userId);
    }

    /** {@inheritdoc} */
    public function getUserDevices(int $userId): array
    {
        return $this->deviceRepository->getUserDevices($userId);
    }

    /** {@inheritdoc} */
    public function startEnrollment(int $userId, string $deviceName, string $issuer = 'Ammonly'): array
    {
        $user = $this->userRepository->findById($userId);
        $account = $user !== null ? $user->getEmail() : 'user-' . $userId;

        $secret = $this->totpService->generateSecret(20);
        $otpauthUri = $this->totpService->buildOtpAuthUri(
            accountName: $account,
            secret: $secret,
            issuer: $issuer,
            digits: 6,
            period: 30
        );

        return [
            'secret'      => $secret,
            'otpauth_uri' => $otpauthUri,
            'qr_svg'      => $this->qrRenderer->renderSvg($otpauthUri, 220),
            'device_name' => $deviceName,
        ];
    }

    /** {@inheritdoc} */
    public function confirmEnrollment(
        int $userId,
        string $deviceName,
        string $secret,
        string $verificationCode
    ): array {
        $matchedStep = $this->totpService->verifyCode(
            code: $verificationCode,
            secret: $secret,
            lastUsedStep: null,
            window: 1
        );

        if ($matchedStep === null) {
            return [
                'success' => false,
                'message' => 'The provided TOTP verification code is invalid or expired.',
            ];
        }

        $encryptedSecret = $this->totpService->encryptSecret($secret);
        $cleanLabel = trim($deviceName) !== '' ? trim($deviceName) : 'Authenticator Device';
        $this->deviceRepository->enrollDevice($userId, $cleanLabel, $encryptedSecret, $matchedStep);

        $recoveryCodes = null;
        if (!$this->recoveryCodeService->hasExistingCodes($userId)) {
            $recoveryCodes = $this->recoveryCodeService->generateAndStoreCodes($userId);
        }

        return [
            'success'        => true,
            'recovery_codes' => $recoveryCodes,
            'message'        => 'MFA device has been successfully registered.',
        ];
    }

    /** {@inheritdoc} */
    public function revokeDevice(int $userId, int $deviceId): bool
    {
        return $this->deviceRepository->revokeDevice($userId, $deviceId);
    }

    /** {@inheritdoc} */
    public function setDefaultDevice(int $userId, int $deviceId): bool
    {
        return $this->deviceRepository->setDefaultDevice($userId, $deviceId);
    }

    /** {@inheritdoc} */
    public function getDefaultDevice(int $userId): ?array
    {
        return $this->deviceRepository->getDefaultDevice($userId);
    }

    /** {@inheritdoc} */
    public function verifyUserMfa(int $userId, string $code): bool
    {
        return $this->verifyUserMfaFactor($userId, $code) !== null;
    }

    /**
     * Verifies TOTP or emergency recovery code and returns the matching `SessionAuthMethod` factor, or `null`.
     */
    public function verifyUserMfaFactor(int $userId, string $code): ?SessionAuthMethod
    {
        $clean = trim($code);
        $isTotp = (bool) preg_match('/^\d{6,8}$/', $clean);
        $isRecovery = (bool) preg_match(
            \App\Modules\Workspace\Start\Users\Application\DTO\MfaVerifyRequestDto::RECOVERY_CODE_REGEX,
            $clean
        );

        if ($isTotp && $this->verifyAgainstTotpDevices($userId, $clean)) {
            return SessionAuthMethod::PasswordLogin;
        }

        if ($isRecovery && $this->recoveryCodeService->verifyCode($userId, $clean)) {
            return SessionAuthMethod::RecoveryCode;
        }

        return null;
    }

    /** {@inheritdoc} */
    public function regenerateRecoveryCodes(int $userId): array
    {
        if (!$this->hasActiveMfa($userId)) {
            return [];
        }

        return $this->recoveryCodeService->regenerateCodes($userId);
    }

    /**
     * Verifies TOTP against user's registered active devices with atomic anti-replay protection.
     */
    private function verifyAgainstTotpDevices(int $userId, string $code): bool
    {
        $tokens = $this->deviceRepository->findActiveDevicesForVerification($userId);

        foreach ($tokens as $token) {
            $secret = $this->totpService->decryptSecret((string) $token['secret_encrypted']);
            $lastStep = isset($token['last_used_step']) ? (int) $token['last_used_step'] : null;
            $period = (int) ($token['period'] ?? 30);
            $algorithm = (string) ($token['algorithm'] ?? 'sha1');
            $digits = (int) ($token['digits'] ?? 6);
            if ($digits < 6 || $digits > 8) {
                $digits = 6;
            }

            $matchedStep = $this->totpService->verifyCode(
                code: $code,
                secret: $secret,
                lastUsedStep: $lastStep,
                window: 1,
                period: $period,
                algorithm: $algorithm,
                digits: $digits
            );

            if (
                $matchedStep !== null
                && $this->deviceRepository->markDeviceStepUsed((int) $token['id'], $matchedStep)
            ) {
                return true;
            }
        }

        return false;
    }
}
