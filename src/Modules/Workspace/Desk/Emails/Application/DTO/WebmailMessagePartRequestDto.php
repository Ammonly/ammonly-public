<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Number;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for Webmail message/MIME-part operations (preview, MDN receipt, vCard import).
 */
final readonly class WebmailMessagePartRequestDto
{
    public function __construct(
        #[Number(min: 1, lessThanMinMessage: 'Mailbox ID must be positive.')]
        public int $mailboxId = 0,
        #[Length(max: 255)]
        public string $folder = 'INBOX',
        #[Required(message: 'Message UID is required.')]
        #[Length(min: 1, max: 128)]
        public string $uid = '',
        #[Length(max: 64)]
        public string $partId = '',
    ) {
    }

    public function resolvedFolder(): string
    {
        $clean = trim($this->folder);

        return $clean !== '' ? $clean : 'INBOX';
    }
}
