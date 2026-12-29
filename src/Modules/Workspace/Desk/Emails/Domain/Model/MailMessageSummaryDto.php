<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Mail Message Summary Data Transfer Object.
 *
 * Lightweight projection for rendering email list rows with fast metadata,
 * flags, priority, threading references, sender information, and preview snippets.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Model
 */
final readonly class MailMessageSummaryDto
{
    /**
     * @param array<string>                $to
     * @param array<string>                $cc
     * @param array<string>                $keywords
     * @param array<string>                $references
     * @param array<MailMessageSummaryDto> $threadMessages
     */
    public function __construct(
        public string $uid,
        public ?string $messageId,
        public string $subject,
        public string $fromName,
        public string $fromEmail,
        public array $to = [],
        public array $cc = [],
        public string $date = '',
        public int $dateTimestamp = 0,
        public int $size = 0,
        public bool $isSeen = false,
        public bool $isFlagged = false,
        public bool $isAnswered = false,
        public bool $isDraft = false,
        public bool $hasAttachments = false,
        public string $snippet = '',
        public string $folder = 'INBOX',
        public array $keywords = [],
        public string $dateRelative = '',
        public string $dateFull = '',
        public ?string $inReplyTo = null,
        public array $references = [],
        public int $priority = 3,
        public int $threadCount = 1,
        public array $threadMessages = [],
    ) {
    }
}
