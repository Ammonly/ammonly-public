<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for revoking or updating an MFA device.
 *
 * @package App\Modules\Workspace\Start\Users\Application\DTO
 */
final class MfaDeviceRevokeRequestDto
{
    #[Required(message: 'Device ID is required.')]
    #[Regex(pattern: '/^[1-9]\d*$/', message: 'Device ID must be a positive integer.')]
    public string $deviceId = '';

    #[Length(max: 256)]
    public string $password = '';

    #[Length(max: 32)]
    public string $mfaCode = '';

    /**
     * MfaDeviceRevokeRequestDto constructor.
     */
    public function __construct(string|int $deviceId = '', string $password = '', string $mfaCode = '')
    {
        $this->deviceId = trim((string) $deviceId);
        $this->password = $password;
        $this->mfaCode = trim($mfaCode);
    }

    public function getDeviceId(): int
    {
        return (int) $this->deviceId;
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'device_id' => $this->deviceId,
            default     => null,
        };
    }

    public function __set(string $name, mixed $value): void
    {
        if ($name === 'device_id') {
            $this->deviceId = trim((string) $value);
        }
    }

    public function __isset(string $name): bool
    {
        return $name === 'device_id';
    }
}
