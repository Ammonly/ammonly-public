<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Mail Folder Status Data Transfer Object.
 *
 * Lightweight counter snapshot returned by IMAP STATUS or JMAP Mailbox/get.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Model
 */
final readonly class MailFolderStatusDto
{
    /**
     * MailFolderStatusDto constructor.
     *
     * @param string   $folderPath    Mailbox folder path.
     * @param int      $totalMessages Total messages in folder.
     * @param int      $unseenMessages Unseen / unread message count.
     * @param int|null $uidNext       Next expected UID.
     * @param int|null $uidValidity   Mailbox validity sequence.
     * @param int|null $highestModseq Highest modification sequence (CONDSTORE).
     */
    public function __construct(
        public string $folderPath,
        public int $totalMessages = 0,
        public int $unseenMessages = 0,
        public ?int $uidNext = null,
        public ?int $uidValidity = null,
        public ?int $highestModseq = null
    ) {
    }
}
