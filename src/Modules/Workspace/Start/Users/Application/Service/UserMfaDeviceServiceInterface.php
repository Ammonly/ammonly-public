<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Interface for User MFA Device and Authentication Credential Management.
 *
 * Manages multi-device enrollment, TOTP verification with anti-replay,
 * SVG QR code presentation, and single-use emergency recovery codes.
 *
 * @package App\Modules\Workspace\Start\Users\Application\Service
 */
interface UserMfaDeviceServiceInterface
{
    /**
     * Checks if user has at least one active enrolled MFA device.
     *
     * @param int $userId User ID.
     * @return bool True if MFA is enabled and active.
     */
    public function hasActiveMfa(int $userId): bool;

    /**
     * Returns list of user's registered MFA devices.
     *
     * @param int $userId User ID.
     * @return array<int, array<string, mixed>> List of device descriptors.
     */
    public function getUserDevices(int $userId): array;

    /**
     * Initiates new authenticator device enrollment session.
     *
     * @param int $userId User ID.
     * @param string $deviceName Device label.
     * @param string $issuer App issuer name.
     * @return array{secret: string, otpauth_uri: string, qr_svg: string, device_name: string}
     */
    public function startEnrollment(int $userId, string $deviceName, string $issuer = 'Ammonly'): array;

    /**
     * Confirms and activates new authenticator device after verifying user-supplied TOTP code.
     *
     * @param int $userId User ID.
     * @param string $deviceName Device label.
     * @param string $secret Plaintext Base32 secret.
     * @param string $verificationCode 6-digit TOTP code.
     * @return array{success: bool, recovery_codes?: array<int, string>, message?: string}
     */
    public function confirmEnrollment(
        int $userId,
        string $deviceName,
        string $secret,
        string $verificationCode
    ): array;

    /**
     * Revokes an existing MFA device.
     *
     * @param int $userId User ID.
     * @param int $deviceId Target device ID.
     * @return bool True on success.
     */
    public function revokeDevice(int $userId, int $deviceId): bool;

    /**
     * Sets an active device as primary default authenticator.
     *
     * @param int $userId User ID.
     * @param int $deviceId Target device ID.
     * @return bool True on success, false if device not found or inactive.
     */
    public function setDefaultDevice(int $userId, int $deviceId): bool;

    /**
     * Returns default authenticator device descriptor for user.
     *
     * @param int $userId User ID.
     * @return array<string, mixed>|null Default device descriptor or null if none.
     */
    public function getDefaultDevice(int $userId): ?array;

    /**
     * Verifies TOTP code or emergency recovery code during user authentication.
     *
     * @param int $userId User ID.
     * @param string $code 6-digit TOTP code or 10-character recovery code.
     * @return bool True if valid, false otherwise.
     */
    public function verifyUserMfa(int $userId, string $code): bool;

    /**
     * Regenerates single-use emergency recovery codes for a user with active MFA.
     *
     * @param int $userId User ID.
     * @return array<int, string> Fresh plaintext recovery codes, or empty array when MFA is inactive.
     */
    public function regenerateRecoveryCodes(int $userId): array;
}

