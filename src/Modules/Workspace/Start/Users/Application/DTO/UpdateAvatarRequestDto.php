<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for updating user profile avatar selection.
 *
 * @package App\Modules\Workspace\Start\Users\Application\DTO
 */
final readonly class UpdateAvatarRequestDto
{
    public function __construct(
        #[MapField('avatar_url', 'avatarUrl')]
        #[Required(message: 'Avatar URL is required.')]
        #[Length(min: 1, max: 255)]
        #[Regex(
            pattern: '#^/assets/images/avatars/avatar-(?:[1-9]|1[0-2])\.svg$#',
            message: 'Invalid avatar selection.'
        )]
        public string $avatarUrl = '',
    ) {
    }
}
