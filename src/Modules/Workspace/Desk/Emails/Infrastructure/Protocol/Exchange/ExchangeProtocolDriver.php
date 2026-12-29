<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Exchange;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailProtocolException;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageDetailDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailOutgoingMessageDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailSendResultDto;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\AbstractMailProtocolDriver;

/**
 * Microsoft Exchange / Office 365 Graph Protocol Driver.
 *
 * Implements Microsoft Graph REST API and EWS integration protocols.
 *
 * @package App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Exchange
 */
final class ExchangeProtocolDriver extends AbstractMailProtocolDriver
{
    /** {@inheritdoc} */
    public function listFolders(): array
    {
        return [
            new MailFolderDto(id: 'inbox', name: 'Inbox', path: 'INBOX', specialUse: 'inbox'),
            new MailFolderDto(id: 'sentitems', name: 'Sent Items', path: 'Sent Items', specialUse: 'sent'),
            new MailFolderDto(id: 'drafts', name: 'Drafts', path: 'Drafts', specialUse: 'drafts'),
            new MailFolderDto(id: 'deleteditems', name: 'Deleted Items', path: 'Deleted Items', specialUse: 'trash'),
        ];
    }

    /** {@inheritdoc} */
    public function getMessageDetail(
        string $folderPath,
        string $messageUid,
        bool $markAsSeen = true
    ): MailMessageDetailDto {
        throw new WebmailProtocolException('Exchange Graph getMessageDetail endpoint is not configured.');
    }

    /** {@inheritdoc} */
    public function sendMessage(MailOutgoingMessageDto $message): MailSendResultDto
    {
        throw new WebmailProtocolException('Exchange Graph sendMessage is not yet implemented.');
    }
}
