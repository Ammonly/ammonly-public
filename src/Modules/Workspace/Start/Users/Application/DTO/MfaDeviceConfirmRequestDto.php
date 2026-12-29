<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for confirming MFA device enrollment.
 *
 * @package App\Modules\Workspace\Start\Users\Application\DTO
 */
final class MfaDeviceConfirmRequestDto
{
    private const string DEFAULT_DEVICE_NAME = 'Google Authenticator';

    #[Required(message: 'Missing required verification parameters.')]
    #[Length(min: 6, max: 128)]
    #[Regex(
        pattern: '/^[A-Za-z2-7=\s\-]+$/',
        message: 'Invalid Base32 characters in TOTP secret.'
    )]
    public string $secret = '';

    #[Required(message: 'Missing required verification parameters.')]
    #[Regex(
        pattern: '/^\d{6,8}$/',
        message: 'Verification code must be 6 to 8 numeric digits.'
    )]
    public string $code = '';

    #[Length(max: 128)]
    public string $deviceName = self::DEFAULT_DEVICE_NAME;

    #[Length(max: 256)]
    public string $password = '';

    #[Length(max: 32)]
    public string $mfaCode = '';

    /**
     * MfaDeviceConfirmRequestDto constructor.
     */
    public function __construct(
        string $secret = '',
        string $code = '',
        string $deviceName = self::DEFAULT_DEVICE_NAME,
        string $password = '',
        string $mfaCode = ''
    ) {
        $this->secret = trim($secret);
        $this->code = trim($code);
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
