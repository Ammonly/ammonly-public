<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for explicitly trusting remote images from a Webmail sender.
 */
final readonly class WebmailTrustSenderDto
{
    public function __construct(
        #[Number(min: 1)]
        public int $mailboxId = 0,
        #[Length(max: 255)]
        public string $folder = 'INBOX',
        #[Required]
        #[Length(min: 1, max: 128)]
        public string $uid = '',
    ) {
    }
}
