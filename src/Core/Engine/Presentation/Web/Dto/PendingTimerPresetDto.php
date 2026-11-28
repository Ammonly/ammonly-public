<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;

/**
 * Validated request DTO for `POST /htmx/engine/tickets/{id}/pending-timer`.
 *
 * Strictly bounds `$hours` to `1..8760` (up to 1 year) and allowlists pending ticket statuses.
 *
 * @package App\Core\Engine\Presentation\Web\Dto
 */
final readonly class PendingTimerPresetDto
{
    public const int MIN_HOURS = 1;
    public const int MAX_HOURS = 8760;

    private const string ERR_HOURS_RANGE = 'Hours must be between 1 and 8760.';

    public const array ALLOWED_PENDING_STATUSES = [
        'pending_reminder',
        'pending_auto_close_plus',
        'pending_auto_close_minus',
        'pending_auto_close_success',
        'pending_auto_close_unsuccessful',
    ];

    public function __construct(
        #[Integer(
            min: self::MIN_HOURS,
            max: self::MAX_HOURS,
            incorrectInputMessage: self::ERR_HOURS_RANGE,
            notNumberMessage: self::ERR_HOURS_RANGE,
            lessThanMinMessage: self::ERR_HOURS_RANGE,
            greaterThanMaxMessage: self::ERR_HOURS_RANGE,
        )]
        public int|string $hours = 24,
        #[In(
            self::ALLOWED_PENDING_STATUSES,
            strict: true,
            message: 'Invalid pending ticket status.',
            skipOnEmpty: true,
        )]
        public string $status = 'pending_reminder',
    ) {
    }

    /** Returns validated integer duration in hours (`1..8760`). */
    public function resolvedHours(): int
    {
        return (int) $this->hours;
    }

    /** Returns validated pending status string. */
    public function resolvedStatus(): string
    {
        return $this->status !== '' ? $this->status : 'pending_reminder';
    }
}
