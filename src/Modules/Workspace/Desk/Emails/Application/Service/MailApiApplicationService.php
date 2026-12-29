<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Application\Contract\MailSenderServiceInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailServer;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailSmtp;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailRepositoryInterface;
use InvalidArgumentException;

/**
 * Application facade orchestrating outgoing SMTP, mail server, mailbox connectivity tests, and template queueing.
 *
 * Isolates Presentation API controllers from direct persistence contracts while preserving full backward
 * compatibility with positional callers passing a repository and sender pair.
 */
final readonly class MailApiApplicationService
{
    public function __construct(
        private MailRepositoryInterface $repository,
        private MailSenderServiceInterface $sender,
    ) {
    }

    /**
     * Resolves an application service instance from either an existing service or a repository + sender pair.
     *
     * @param self|MailRepositoryInterface|object $source
     */
    public static function fromSource(
        object $source,
        ?MailSenderServiceInterface $sender = null,
    ): self {
        if ($source instanceof self) {
            return $source;
        }
        if ($source instanceof MailRepositoryInterface && $sender !== null) {
            return new self($source, $sender);
        }

        throw new InvalidArgumentException(
            'Expected MailApiApplicationService or MailRepositoryInterface paired with MailSenderServiceInterface.'
        );
    }

    public function findSmtpConfiguration(int $smtpId): ?MailSmtp
    {
        return $this->repository->findSmtpById($smtpId);
    }

    /**
     * @return array{success: bool, message: string}
     */
    public function testSmtpConnection(MailSmtp $smtp, string $recipientEmail): array
    {
        return $this->sender->testConnection($smtp, $recipientEmail);
    }

    public function findMailServer(int $serverId): ?MailServer
    {
        return $this->repository->findMailServerById($serverId);
    }

    /**
     * @return array{success: bool, message: string}
     */
    public function testMailServerConnection(MailServer $server): array
    {
        return $this->sender->testMailServerConnection($server);
    }

    public function findUserMailbox(int $mailboxId): ?UserMailbox
    {
        return $this->repository->findUserMailboxById($mailboxId);
    }

    /**
     * @return array{success: bool, message: string}
     */
    public function testMailboxConnection(UserMailbox $mailbox, MailServer $server): array
    {
        return $this->sender->testMailboxConnection($mailbox, $server);
    }

    /**
     * @param array<string, scalar> $params
     */
    public function enqueueTemplateEmail(
        string $templateCode,
        string $recipientEmail,
        ?string $recipientName,
        array $params,
        string $priority = 'normal',
        string $languageCode = 'en',
    ): int {
        return $this->sender->enqueueFromTemplate(
            templateCode: $templateCode,
            recipientEmail: $recipientEmail,
            recipientName: $recipientName,
            params: $params,
            priority: $priority,
            languageCode: $languageCode
        );
    }
}
