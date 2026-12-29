<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for confirming password reset with single-use cryptographic token.
 *
 * @package App\Modules\Workspace\Start\Users\Application\DTO
 */
final class PasswordResetConfirmRequestDto
{
    #[Required(message: 'Password reset token is required.')]
    #[Regex(
        pattern: '/^[a-fA-F0-9]{64}$/',
        message: 'Password reset token must be a 64-character hexadecimal string.'
    )]
    public string $token = '';

    #[Required(message: 'New password is required.')]
    #[Length(min: 12, max: 256, lessThanMinMessage: 'Password must be at least 12 characters.')]
    public string $newPassword = '';

    /**
     * PasswordResetConfirmRequestDto constructor.
     *
     * @param string $token Reset token string.
     * @param string $newPassword New password.
     * @param string $password Alias password parameter.
     */
    public function __construct(
        string $token = '',
        string $newPassword = '',
        string $password = ''
    ) {
        $this->token = trim($token);
        $resolvedPassword = $newPassword !== '' ? $newPassword : $password;
        $this->newPassword = $resolvedPassword;
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'new_password' => $this->newPassword,
            'password'     => $this->newPassword,
            default        => null,
        };
    }

    public function __set(string $name, mixed $value): void
    {
        if (in_array($name, ['new_password', 'password'], true) && $this->newPassword === '') {
            $this->newPassword = (string) $value;
        }
    }

    public function __isset(string $name): bool
    {
        return in_array($name, ['new_password', 'password'], true);
    }
}
