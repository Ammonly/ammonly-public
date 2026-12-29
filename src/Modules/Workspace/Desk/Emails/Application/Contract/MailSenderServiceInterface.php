<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailQueueItem;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailServer;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailSmtp;

/**
 * Mail Delivery & Queue Dispatching Service Contract.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Contract
 */
interface MailSenderServiceInterface
{
    /**
     * Enqueues an email for asynchronous delivery from a template.
     *
     * @param string                $templateCode   Template identifier code.
     * @param string                $recipientEmail Target recipient email.
     * @param string|null           $recipientName  Optional recipient name.
     * @param array<string, scalar> $params         Replacement parameters map.
     * @param string                $priority       Delivery priority (urgent, high, normal).
     * @param string                $languageCode   Preferred language code.
     * @return int Enqueued queue record ID.
     */
    public function enqueueFromTemplate(
        string $templateCode,
        string $recipientEmail,
        ?string $recipientName = null,
        array $params = [],
        string $priority = 'normal',
        string $languageCode = 'en'
    ): int;

    /**
     * Directly delivers an email item via SMTP transport.
     *
     * @param MailQueueItem $item Queue record item.
     * @param MailSmtp      $smtp SMTP configuration.
     * @return bool True on successful transmission.
     */
    public function sendQueueItem(MailQueueItem $item, MailSmtp $smtp): bool;

    /**
     * Tests live connectivity and credentials for an SMTP configuration.
     *
     * @param MailSmtp $smtp          SMTP configuration instance.
     * @param string   $testRecipient Target test recipient address.
     * @return array{success: bool, message: string} Result descriptor.
     */
    public function testConnection(MailSmtp $smtp, string $testRecipient): array;

    /**
     * Tests socket connectivity to IMAP and SMTP ports of a mail server.
     *
     * @param MailServer $server Mail server configuration.
     * @return array{success: bool, message: string} Result descriptor.
     */
    public function testMailServerConnection(MailServer $server): array;

    /**
     * Tests live connectivity for a client mailbox.
     *
     * @param UserMailbox $mailbox Mailbox model instance.
     * @param MailServer    $server  Mail server model instance.
     * @return array{success: bool, message: string} Result descriptor.
     */
    public function testMailboxConnection(UserMailbox $mailbox, MailServer $server): array;
}
