<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;

/**
 * DAV Device Domain Model.
 *
 * Represents an enrolled mobile or desktop synchronization device paired via unique sync token.
 *
 * @package App\Modules\Workspace\Desk\Dav\Domain\Model
 */
final readonly class DavDevice
{
    /**
     * DavDevice constructor.
     *
     * @param int $id Primary database identifier.
     * @param int $userId Owner user identifier.
     * @param string $deviceName User-friendly label (e.g. iPhone 15 Pro, Work Laptop).
     * @param string $deviceType Device platform ('ios', 'android', 'macos', 'other').
     * @param string $syncToken Secret unique device pairing token.
     * @param DateTimeImmutable|null $lastSyncAt Last recorded synchronization timestamp.
     * @param bool $isActive Whether the device pairing is currently active and allowed.
     * @param DateTimeImmutable $createdAt Enrollment timestamp.
     */
    public function __construct(
        public int $id,
        public int $userId,
        public string $deviceName,
        public string $deviceType,
        public string $syncToken,
        public ?DateTimeImmutable $lastSyncAt,
        public bool $isActive,
        public DateTimeImmutable $createdAt
    ) {
    }

    /**
     * Serializes device to associative array representation for API responses.
     *
     * @param string $baseUrl Base URL for configuration links.
     * @return array<string, mixed> Serialized dictionary.
     */
    public function toArray(string $baseUrl = '', bool $includeSecretToken = true): array
    {
        $maskedToken = $this->syncToken !== ''
            ? substr($this->syncToken, 0, 6) . '••••'
            : '';
        $exposedToken = $includeSecretToken ? $this->syncToken : $maskedToken;
        $setupUrl = $includeSecretToken ? rtrim($baseUrl, '/') . '/dav/setup/' . $this->syncToken : null;
        $profileUrl = $includeSecretToken
            ? rtrim($baseUrl, '/') . '/dav/profile/' . $this->syncToken . '.mobileconfig'
            : null;

        return [
            'id'           => $this->id,
            'user_id'      => $this->userId,
            'device_name'  => $this->deviceName,
            'device_type'  => $this->deviceType,
            'sync_token'   => $exposedToken,
            'setup_url'    => $setupUrl,
            'profile_url'  => $profileUrl,
            'last_sync_at' => $this->lastSyncAt?->format('Y-m-d H:i:s'),
            'is_active'    => $this->isActive,
            'created_at'   => $this->createdAt->format('Y-m-d H:i:s'),
        ];
    }
}
