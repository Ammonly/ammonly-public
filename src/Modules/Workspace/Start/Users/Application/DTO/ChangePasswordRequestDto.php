<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for user password changes.
 *
 * @package App\Modules\Workspace\Start\Users\Application\DTO
 */
final readonly class ChangePasswordRequestDto
{
    private const string MSG_REQUIRED = 'All password fields are required.';

    public function __construct(
        #[MapField('current_password', 'currentPassword')]
        #[Required(message: self::MSG_REQUIRED)]
        #[Length(min: 1, max: 256)]
        public string $currentPassword = '',
        #[MapField('new_password', 'newPassword')]
        #[Required(message: self::MSG_REQUIRED)]
        #[Length(min: 1, max: 256)]
        public string $newPassword = '',
        #[MapField('confirm_password', 'confirmPassword')]
        #[Required(message: self::MSG_REQUIRED)]
        #[Length(min: 1, max: 256)]
        public string $confirmPassword = '',
        #[MapField('keep_current_session', 'keepCurrentSession')]
        public bool $keepCurrentSession = false,
    ) {
    }
}
