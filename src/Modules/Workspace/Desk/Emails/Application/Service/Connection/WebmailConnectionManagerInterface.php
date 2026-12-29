<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Connection;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailProtocolDriverInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailAuthException;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;

/**
 * Contract for establishing and resolving authenticated protocol driver connections.
 */
interface WebmailConnectionManagerInterface
{
    /**
     * Connects and returns an authenticated protocol driver for the given mailbox.
     *
     * @param UserMailbox $mailbox Mailbox entity with encrypted credentials.
     * @return MailProtocolDriverInterface Connected protocol driver.
     * @throws WebmailAuthException When credentials decryption or driver connection fails.
     */
    public function connectDriver(UserMailbox $mailbox): MailProtocolDriverInterface;
}
