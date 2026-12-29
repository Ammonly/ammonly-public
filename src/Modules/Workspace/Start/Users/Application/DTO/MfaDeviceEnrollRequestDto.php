<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;

/**
 * Data Transfer Object for initiating MFA device enrollment.
 *
 * @package App\Modules\Workspace\Start\Users\Application\DTO
 */
final class MfaDeviceEnrollRequestDto
{
    private const string DEFAULT_DEVICE_NAME = 'Google Authenticator';

    #[Length(max: 128)]
    public string $deviceName = self::DEFAULT_DEVICE_NAME;

    #[Length(max: 256)]
    public string $password = '';

    #[Length(max: 32)]
    public string $mfaCode = '';

    /**
     * MfaDeviceEnrollRequestDto constructor.
     *
     * @param string $deviceName Device label.
     * @param string $password Optional step-up password.
     * @param string $mfaCode Optional step-up TOTP or recovery code for SSO-only users.
     */
    public function __construct(
        string $deviceName = self::DEFAULT_DEVICE_NAME,
        string $password = '',
        string $mfaCode = ''
    ) {
        $this->deviceName = trim($deviceName) !== '' ? trim($deviceName) : self::DEFAULT_DEVICE_NAME;
        $this->password = $password;
        $this->mfaCode = trim($mfaCode);
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'device_name' => $this->deviceName,
            default       => null,
        };
    }

    public function __set(string $name, mixed $value): void
    {
        if ($name === 'device_name') {
            $this->deviceName = trim((string) $value);
        }
    }

    public function __isset(string $name): bool
    {
        return $name === 'device_name';
    }
}
