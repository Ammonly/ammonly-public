<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\Administrator\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Email;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for creating a platform administrator without privilege mass-assignment.
 *
 * @package App\Modules\Admin\Administrator\Application\DTO
 */
final readonly class CreateAdministratorRequestDto
{
    public function __construct(
        #[Required(message: 'Username is required.')]
        #[Length(min: 3, max: 64)]
        public string $username = '',
        #[Required(message: 'Email address is required.')]
        #[Email(message: 'Invalid email address provided.')]
        #[Length(max: 191)]
        public string $email = '',
        #[Length(max: 255, skipOnEmpty: true)]
        public string $password = '',
        #[Length(max: 255, skipOnEmpty: true)]
        public string $plainPassword = '',
        #[Length(min: 2, max: 10)]
        public string $locale = 'en',
    ) {
    }

    /**
     * Resolves plaintext password from either password or plain_password input field.
     */
    public function resolvedPassword(): string
    {
        return $this->password !== '' ? $this->password : $this->plainPassword;
    }
}
