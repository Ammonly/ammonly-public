<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated immutable DTO for storefront customer password reset confirmation (`POST /cms/reset-password`).
 */
#[NormalizeCmsPasswordResetConfirmData]
final readonly class CmsPasswordResetConfirmDto
{
    public function __construct(
        #[Trim]
        #[Required(message: 'Password reset token is required.')]
        #[Regex(
            pattern: '/^[a-fA-F\d]{64}$/',
            message: 'Password reset token must be a 64-character hexadecimal string.'
        )]
        public string $token = '',
        #[Required(message: 'New password is required.')]
        #[Length(min: 12, max: 256, lessThanMinMessage: 'Password must be at least 12 characters.')]
        public string $newPassword = '',
        #[Length(max: 256, skipOnEmpty: true)]
        public ?string $confirmPassword = null,
    ) {
    }

    public function hasConfirmationMismatch(): bool
    {
        return $this->confirmPassword !== null && !hash_equals($this->newPassword, $this->confirmPassword);
    }
}
