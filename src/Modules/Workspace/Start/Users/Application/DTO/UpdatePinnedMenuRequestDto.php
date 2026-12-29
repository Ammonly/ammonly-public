<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Validated request DTO for toggling user pinned menu visibility.
 *
 * @package App\Modules\Workspace\Start\Users\Application\DTO
 */
final readonly class UpdatePinnedMenuRequestDto
{
    public function __construct(
        #[MapField('hide_pinned_menu', 'hidePinnedMenu')]
        public bool $hidePinnedMenu = false,
    ) {
    }
}
