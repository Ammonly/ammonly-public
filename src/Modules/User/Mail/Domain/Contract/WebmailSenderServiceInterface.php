<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Mail\Domain\Model\MailOutgoingMessageDto;
use App\Modules\Mail\Domain\Model\MailSendResultDto;

/**
 * Webmail Sender Service Contract.
 *
 * Dispatches outgoing MIME messages over SMTP and stores copies in Sent folders.
 *
 * @package App\Modules\Mail\Domain\Contract
 */
interface WebmailSenderServiceInterface
{
    /**
     * Sends message drafted in compose view.
     *
     * @param int                    $userId  Current user ID.
     * @param MailOutgoingMessageDto $message Outgoing message payload.
     * @return MailSendResultDto Send status DTO with message ID or error.
     */
    public function sendMessage(int $userId, MailOutgoingMessageDto $message): MailSendResultDto;

    /**
     * Stores message draft in Drafts folder.
     *
     * @param int                    $userId  Current user ID.
     * @param MailOutgoingMessageDto $message Outgoing message payload.
     * @return string Stored draft message UID.
     */
    public function saveDraft(int $userId, MailOutgoingMessageDto $message): string;
}
