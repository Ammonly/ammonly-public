<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Number;

/**
 * Validated request DTO for moving a menu item up or down (`POST /api/v1/menu/items/{id}/move`).
 */
final readonly class MenuMoveRequestDto
{
    public function __construct(
        #[In(['up', 'down'])]
        public string $direction = 'up',
        #[Number(min: 1, max: 4, skipOnEmpty: true)]
        public ?int $targetTierId = null,
    ) {
    }
}
