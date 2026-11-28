<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for `PUT /api/v1/engine/grid-tabs/{id}`.
 *
 * @package App\Core\Grid\Widget\Application\Dto
 */
final readonly class UpdateGridTabRequestDto
{
    public function __construct(
        #[Required(message: 'label is required.')]
        #[Length(min: 1, max: 128)]
        public string $label = '',
        #[Length(max: 64)]
        #[Regex('/^[a-zA-Z0-9\s_-]*$/', message: 'icon_class contains invalid characters.')]
        public string $iconClass = 'bi bi-grid-1x2',
        public ?bool $isShared = null,
    ) {
    }
}
