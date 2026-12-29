<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Outgoing Mail Message Data Transfer Object.
 *
 * Encapsulates message payload for sending via SMTP or storing in Drafts,
 * including RFC 5322 threading headers, priority, MDN receipt requests, and format mode.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Model
 */
final readonly class MailOutgoingMessageDto
{
    /**
     * @param array<string>               $to
     * @param array<string>               $cc
     * @param array<string>               $bcc
     * @param array<array<string, mixed>> $attachments
     * @param array<string>               $references
     */
    public function __construct(
        public int $mailboxId,
        public string $fromEmail,
        public string $fromName,
        public array $to,
        public array $cc = [],
        public array $bcc = [],
        public string $subject = '',
        public string $htmlBody = '',
        public string $textBody = '',
        public array $attachments = [],
        public ?string $replyToMessageId = null,
        public ?string $existingDraftUid = null,
        public array $references = [],
        public ?string $replyToEmail = null,
        public int $priority = 3,
        public bool $requestReadReceipt = false,
        public bool $isPlainTextOnly = false,
        public ?string $repliedMessageFolder = null,
        public ?string $repliedMessageUid = null,
        public bool $smimeSign = false,
        public bool $smimeEncrypt = false,
    ) {
    }
}
