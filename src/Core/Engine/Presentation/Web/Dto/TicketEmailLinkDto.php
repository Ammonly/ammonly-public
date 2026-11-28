<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\EmptyCondition\WhenNull;
use Yiisoft\Validator\Rule\Integer;

/**
 * Validated request DTO for `POST /htmx/engine/{module}/{id}/emails/link`.
 *
 * @package App\Core\Engine\Presentation\Web\Dto
 */
final readonly class TicketEmailLinkDto
{
    private const string ERR_EMAIL_ID = 'email_id must be a positive integer.';

    public function __construct(
        #[Data('email_id')]
        #[Integer(
            min: 1,
            incorrectInputMessage: self::ERR_EMAIL_ID,
            notNumberMessage: self::ERR_EMAIL_ID,
            lessThanMinMessage: self::ERR_EMAIL_ID,
            skipOnEmpty: new WhenNull(),
        )]
        public int|string|null $emailId = null,
    ) {
    }

    /** Returns validated positive email ID, or `0` when omitted. */
    public function resolvedEmailId(): int
    {
        return $this->emailId !== null ? (int) $this->emailId : 0;
    }
}
