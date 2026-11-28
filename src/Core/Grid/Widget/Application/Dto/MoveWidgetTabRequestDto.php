<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Number;

/**
 * Validated request DTO for `PATCH /api/v1/engine/widgets/{id}/tab`.
 *
 * `tabId = null` or `0` moves the widget back to the default Primary ("Podstawowa") tab.
 *
 * @package App\Core\Grid\Widget\Application\Dto
 */
final readonly class MoveWidgetTabRequestDto
{
    public function __construct(
        #[Number(min: 0, max: 2147483647, skipOnEmpty: true)]
        public ?int $tabId = null,
    ) {
    }
}
