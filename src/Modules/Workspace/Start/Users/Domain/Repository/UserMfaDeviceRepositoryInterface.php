<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain persistence contract for user TOTP MFA authenticator devices.
 *
 * @package App\Modules\Workspace\Start\Users\Domain\Repository
 */
interface UserMfaDeviceRepositoryInterface
{
    public function hasActiveTotpDevice(int $userId): bool;

    public function hasAnyActiveMfaFactor(int $userId): bool;

    /**
     * @return list<array<string, mixed>>
     */
    public function getUserDevices(int $userId): array;

    /**
     * @return array<string, mixed>|null
     */
    public function getDefaultDevice(int $userId): ?array;

    /**
     * Atomically inserts an enrolled TOTP device, assigns default flag, and synchronizes user MFA status.
     */
    public function enrollDevice(
        int $userId,
        string $deviceName,
        string $encryptedSecret,
        int $matchedStep
    ): void;

    /**
     * Atomically revokes an owned TOTP device, promotes a fallback default device if needed, and syncs user status.
     */
    public function revokeDevice(int $userId, int $deviceId): bool;

    public function setDefaultDevice(int $userId, int $deviceId): bool;

    /**
     * @return list<array<string, mixed>>
     */
    public function findActiveDevicesForVerification(int $userId): array;

    public function markDeviceStepUsed(int $deviceId, int $matchedStep): bool;

    /**
     * Synchronizes `is_mfa_enabled` on the user record across both TOTP devices and WebAuthn credentials.
     *
     * @return bool True if user still has at least one active MFA factor.
     */
    public function syncUserMfaStatus(int $userId): bool;
}
