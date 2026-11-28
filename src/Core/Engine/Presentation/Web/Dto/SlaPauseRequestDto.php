<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;

/**
 * Validated request DTO for `POST /htmx/engine/tickets/{id}/sla-pause`.
 *
 * @package App\Core\Engine\Presentation\Web\Dto
 */
final readonly class SlaPauseRequestDto
{
    private const array ALLOWED_MODES = ['toggle', 'pause', 'resume'];

    public function __construct(
        #[In(
            self::ALLOWED_MODES,
            strict: true,
            message: 'Invalid SLA pause mode.',
            skipOnEmpty: true,
        )]
        public string $mode = 'toggle',
    ) {
    }

    /** Resolves normalized SLA pause mode (`toggle`, `pause`, or `resume`). */
    public function resolvedMode(): string
    {
        return $this->mode !== '' ? $this->mode : 'toggle';
    }
}
