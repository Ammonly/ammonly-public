<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Calendar\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for public Calendar RSVP confirmation and status updates.
 */
final readonly class CalendarRsvpInputDto
{
    public function __construct(
        #[Length(max: 512)]
        public string $token = '',
        #[Length(max: 32)]
        public string $response = '',
        #[Length(max: 8)]
        public string $lang = 'pl',
    ) {
    }
}
