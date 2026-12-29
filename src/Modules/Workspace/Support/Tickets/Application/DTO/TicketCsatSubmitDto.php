<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Support\Tickets\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for public Helpdesk CSAT satisfaction rating submissions.
 */
final readonly class TicketCsatSubmitDto
{
    public function __construct(
        #[Required]
        #[Number(min: 1, max: 5)]
        public int $rating = 0,
        #[Length(max: 2000)]
        public ?string $csatComment = null,
    ) {
    }
}
