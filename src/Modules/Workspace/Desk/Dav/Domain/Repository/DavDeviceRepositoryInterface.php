<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Dav\Domain\Model\DavDevice;

/**
 * DAV Device Repository Contract Interface.
 *
 * Defines persistence and query operations for mobile and desktop DAV synchronization devices.
 *
 * @package App\Modules\Workspace\Desk\Dav\Domain\Repository
 */
interface DavDeviceRepositoryInterface
{
    /**
     * Lists all active DAV devices for a user.
     *
     * @param int $userId Owner user ID.
     * @return array<int, DavDevice> Collection of enrolled devices.
     */
    public function listByUser(int $userId): array;

    /**
     * Enrolls and persists a new DAV synchronization device.
     *
     * @param int $userId Owner user ID.
     * @param string $deviceName Human-readable device label.
     * @param string $deviceType Device platform category ('ios', 'android', 'macos', 'other').
     * @return DavDevice Newly enrolled device model.
     */
    public function create(int $userId, string $deviceName, string $deviceType): DavDevice;

    /**
     * Revokes and removes an enrolled synchronization device.
     *
     * @param int $deviceId Device primary ID.
     * @param int $userId Owner user ID (for authorization check).
     * @return bool True if device was removed.
     */
    public function delete(int $deviceId, int $userId): bool;

    /**
     * Finds an active device by its secret pairing sync token.
     *
     * @param string $token Unique sync token string.
     * @return DavDevice|null Device instance if valid and active, null otherwise.
     */
    public function findByToken(string $token): ?DavDevice;

    /**
     * Updates the last synchronization timestamp for a device.
     *
     * @param int $deviceId Device ID.
     * @return bool True on success.
     */
    public function touchSync(int $deviceId): bool;
}
