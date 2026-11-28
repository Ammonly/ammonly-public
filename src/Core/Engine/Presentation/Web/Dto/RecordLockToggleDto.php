<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;

/**
 * Validated request DTO for `POST /htmx/engine/{module}/{id}/lock`.
 *
 * @package App\Core\Engine\Presentation\Web\Dto
 */
final readonly class RecordLockToggleDto
{
    private const array ALLOWED_MODES = ['toggle', 'lock', 'unlock'];

    public function __construct(
        #[In(
            self::ALLOWED_MODES,
            strict: true,
            message: 'Invalid record lock mode.',
            skipOnEmpty: true,
        )]
        public string $mode = 'toggle',
    ) {
    }

    /** Returns normalized lock operation mode (`toggle`, `lock`, or `unlock`). */
    public function resolvedMode(): string
    {
        return $this->mode !== '' ? $this->mode : 'toggle';
    }
}
