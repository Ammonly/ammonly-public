<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Dav\Domain\Model\DavDevice;
use App\Modules\Workspace\Desk\Dav\Domain\Repository\DavDeviceRepositoryInterface;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use BackedEnum;

/**
 * Resolves and verifies DAV device tokens, active non-AI user eligibility, and sync touch debouncing.
 */
final readonly class DavDeviceOnboardingService
{
    private const int TOUCH_SYNC_DEBOUNCE_SECONDS = 300;
    public const string STATUS_OK = 'ok';
    public const string STATUS_INVALID_TOKEN = 'invalid_token';
    public const string STATUS_USER_UNAVAILABLE = 'user_unavailable';

    public function __construct(
        private DavDeviceRepositoryInterface $deviceRepo,
        private UserRepositoryInterface $userRepo,
    ) {
    }

    /**
     * @return array{status: string, device: ?DavDevice, email: string}
     */
    public function verifyDeviceToken(string $token): array
    {
        $device = $token !== '' ? $this->deviceRepo->findByToken($token) : null;
        if ($device === null || !$device->isActive || !hash_equals($device->syncToken, $token)) {
            return ['status' => self::STATUS_INVALID_TOKEN, 'device' => null, 'email' => ''];
        }

        $user = $this->userRepo->findById($device->userId);
        if ($user === null || !$this->isUserActiveForDav($user)) {
            return ['status' => self::STATUS_USER_UNAVAILABLE, 'device' => null, 'email' => ''];
        }

        return ['status' => self::STATUS_OK, 'device' => $device, 'email' => $user->getEmail()];
    }

    public function touchDeviceSyncIfDue(DavDevice $device): void
    {
        if (
            $device->lastSyncAt === null
            || (time() - $device->lastSyncAt->getTimestamp()) >= self::TOUCH_SYNC_DEBOUNCE_SECONDS
        ) {
            $this->deviceRepo->touchSync($device->id);
        }
    }

    private function isUserActiveForDav(object $user): bool
    {
        if (method_exists($user, 'isAiAgent') && $user->isAiAgent()) {
            return false;
        }
        $status = method_exists($user, 'getStatus')
            ? strtolower(trim((string) $user->getStatus()))
            : '';
        if ($status !== '' && $status !== 'active') {
            return false;
        }

        return $this->isEntitySpecialAccessAvailable($user);
    }

    private function isEntitySpecialAccessAvailable(object $user): bool
    {
        if (method_exists($user, 'getSpecialAccess')) {
            $raw = $user->getSpecialAccess();
            $access = $raw instanceof BackedEnum ? (int) $raw->value : (int) $raw;

            return $access === 1;
        }
        if (property_exists($user, 'specialAccess')) {
            $raw = $user->specialAccess;
            $access = $raw instanceof BackedEnum ? (int) $raw->value : (int) $raw;

            return $access === 1;
        }

        return false;
    }
}
