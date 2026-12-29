<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for initiating password reset requests.
 *
 * @package App\Modules\Workspace\Start\Users\Application\DTO
 */
final class PasswordResetInitiateRequestDto
{
    #[Required(message: 'Login or email identifier is required.')]
    #[Length(min: 3, max: 255)]
    public string $login = '';

    #[Length(max: 10)]
    public string $locale = '';

    /**
     * PasswordResetInitiateRequestDto constructor.
     *
     * @param string $login Identifier (username or email).
     * @param string $email Alias email identifier.
     * @param string $locale Preferred locale code.
     */
    public function __construct(
        string $login = '',
        string $email = '',
        string $locale = ''
    ) {
        $resolved = $login !== '' ? $login : $email;
        $this->login = trim($resolved);
        $this->locale = trim($locale);
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'email'  => $this->login,
            default  => null,
        };
    }

    public function __set(string $name, mixed $value): void
    {
        if ($name === 'email' && $this->login === '') {
            $this->login = trim((string) $value);
        }
    }

    public function __isset(string $name): bool
    {
        return $name === 'email';
    }
}
