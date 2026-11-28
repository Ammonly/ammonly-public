<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dashboard\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for inline Dashboard calendar event actions (`complete`, `cancel`, `postpone`).
 *
 * @package App\Modules\Dashboard\Application\DTO
 */
final readonly class CalendarEventActionRequestDto
{
    public function __construct(
        #[Required(message: 'Action is required.')]
        #[In(values: ['complete', 'cancel', 'postpone'], message: 'Unsupported calendar action.')]
        public string $action = '',
        #[Length(max: 32, skipOnEmpty: true)]
        public ?string $startDate = null,
        #[Length(max: 32, skipOnEmpty: true)]
        public ?string $endDate = null,
        #[Length(max: 32, skipOnEmpty: true)]
        public ?string $newStartDate = null,
        #[Length(max: 32, skipOnEmpty: true)]
        public ?string $newEndDate = null,
        #[Length(max: 64, skipOnEmpty: true)]
        public ?string $preset = null,
        #[Number(min: 1, max: 525600, skipOnEmpty: true)]
        public ?int $offsetMinutes = null,
    ) {
    }
}
