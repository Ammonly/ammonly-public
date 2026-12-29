<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Exception thrown when a mail server configuration is not found.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Exception
 */
final class MailServerNotFoundException extends RuntimeException
{
    /**
     * Creates an instance for missing mail server configuration.
     *
     * @param int $serverId Mail server identifier.
     * @param string $mailboxEmail Mailbox address.
     * @return self New exception instance.
     */
    public static function forMailbox(int $serverId, string $mailboxEmail): self
    {
        return new self(
            sprintf('Mail server ID %d not found for mailbox %s', $serverId, $mailboxEmail)
        );
    }
}
