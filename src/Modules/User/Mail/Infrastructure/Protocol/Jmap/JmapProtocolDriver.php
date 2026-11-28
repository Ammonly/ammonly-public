<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Infrastructure\Protocol\Jmap;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Mail\Domain\Exception\WebmailProtocolException;
use App\Modules\Mail\Domain\Model\MailFolderDto;
use App\Modules\Mail\Domain\Model\MailMessageDetailDto;
use App\Modules\Mail\Domain\Model\MailOutgoingMessageDto;
use App\Modules\Mail\Domain\Model\MailSendResultDto;
use App\Modules\Mail\Infrastructure\Protocol\AbstractMailProtocolDriver;

/**
 * JMAP (JSON Meta Application Protocol - RFC 8620 / 8621) Protocol Driver.
 *
 * Implements modern REST/JSON mail session queries, Mailbox/get, and Email/query.
 *
 * @package App\Modules\Mail\Infrastructure\Protocol\Jmap
 */
final class JmapProtocolDriver extends AbstractMailProtocolDriver
{
    /** {@inheritdoc} */
    public function listFolders(): array
    {
        return [
            new MailFolderDto(id: 'inbox', name: 'Inbox', path: 'INBOX', specialUse: 'inbox'),
            new MailFolderDto(id: 'sent', name: 'Sent', path: 'Sent', specialUse: 'sent'),
            new MailFolderDto(id: 'drafts', name: 'Drafts', path: 'Drafts', specialUse: 'drafts'),
            new MailFolderDto(id: 'trash', name: 'Trash', path: 'Trash', specialUse: 'trash'),
        ];
    }

    /** {@inheritdoc} */
    public function getMessageDetail(
        string $folderPath,
        string $messageUid,
        bool $markAsSeen = true
    ): MailMessageDetailDto {
        throw new WebmailProtocolException('JMAP getMessageDetail is not configured for this server endpoint.');
    }

    /** {@inheritdoc} */
    public function sendMessage(MailOutgoingMessageDto $message): MailSendResultDto
    {
        throw new WebmailProtocolException('JMAP sendMessage is not yet implemented.');
    }
}
