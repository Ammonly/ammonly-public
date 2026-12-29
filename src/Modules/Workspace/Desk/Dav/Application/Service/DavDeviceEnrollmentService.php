<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Dav\Application\DTO\DavCreateDeviceDto;
use App\Modules\Workspace\Desk\Dav\Domain\Repository\DavDeviceRepositoryInterface;
use InvalidArgumentException;

/**
 * Application service coordinating CalDAV/CardDAV device enrollment, listing, and revocation.
 */
final readonly class DavDeviceEnrollmentService
{
    public function __construct(
        private DavDeviceRepositoryInterface $deviceRepository,
    ) {
    }

    public static function fromSource(object $source): self
    {
        if ($source instanceof self) {
            return $source;
        }
        if ($source instanceof DavDeviceRepositoryInterface) {
            return new self($source);
        }

        throw new InvalidArgumentException('Unsupported DAV device enrollment source.');
    }

    /** @return list<array<string, mixed>> */
    public function listSerializedDevices(int $userId, string $baseUrl): array
    {
        $items = [];
        foreach ($this->deviceRepository->listByUser($userId) as $device) {
            $items[] = $device->toArray($baseUrl, false);
        }

        return $items;
    }

    /** @return array<string, mixed> */
    public function enrollDevice(int $userId, ?DavCreateDeviceDto $dto, string $baseUrl): array
    {
        $deviceName = $dto instanceof DavCreateDeviceDto ? $dto->device_name : '';
        $deviceType = $dto instanceof DavCreateDeviceDto ? $dto->device_type : 'ios';
        $device = $this->deviceRepository->create($userId, $deviceName, $deviceType);

        return $device->toArray($baseUrl, true);
    }

    public function revokeDevice(int $deviceId, int $userId): bool
    {
        return $this->deviceRepository->delete($deviceId, $userId);
    }
}
