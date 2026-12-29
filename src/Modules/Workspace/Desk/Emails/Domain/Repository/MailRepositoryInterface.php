<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailQueueItem;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailServer;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailSmtp;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailTemplate;

/**
 * Mail Repository Contract Interface.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Repository
 */
interface MailRepositoryInterface
{
    /**
     * Finds mail server configuration by ID.
     *
     * @param int $id Mail server ID.
     * @return MailServer|null Mail server instance or null.
     */
    public function findMailServerById(int $id): ?MailServer;

    /**
     * Finds default active mail server.
     *
     * @return MailServer|null Default server or first active.
     */
    public function findDefaultMailServer(): ?MailServer;

    /**
     * Finds all active mail servers accessible to users.
     *
     * @return array<int, MailServer> List of active servers.
     */
    public function findAllActiveServers(): array;

    /**
     * Finds user mailbox by ID.
     *
     * @param int $id User mailbox ID.
     * @return UserMailbox|null Mailbox instance or null.
     */
    public function findUserMailboxById(int $id): ?UserMailbox;

    /**
     * Finds non-deleted user mailbox by email address and optional mail server ID.
     *
     * @param string   $email    Normalized email address.
     * @param int|null $serverId Optional mail server primary key filter.
     * @return UserMailbox|null Matching mailbox or null.
     */
    public function findMailboxByEmail(string $email, ?int $serverId = null): ?UserMailbox;

    /**
     * Finds active SMTP configuration by ID.
     *
     * @param int $id SMTP record ID.
     * @return MailSmtp|null SMTP model instance or null.
     */
    public function findSmtpById(int $id): ?MailSmtp;

    /**
     * Finds default active SMTP server.
     *
     * @return MailSmtp|null Default SMTP server or first active.
     */
    public function findDefaultSmtp(): ?MailSmtp;

    /**
     * Finds template by unique code and language.
     *
     * @param string $code Template machine code.
     * @param string $languageCode Preferred language code.
     * @return MailTemplate|null Template model instance or null.
     */
    public function findTemplateByCode(string $code, string $languageCode = 'en'): ?MailTemplate;

    /**
     * Enqueues an outgoing email message.
     *
     * @param MailQueueItem $item Queue item model.
     * @return int Inserted queue record ID.
     */
    public function enqueue(MailQueueItem $item): int;

    /**
     * Fetches pending email queue items eligible for sending.
     *
     * @param int $limit Maximum records to fetch.
     * @return array<int, MailQueueItem> Array of pending queue items.
     */
    public function findPendingQueueItems(int $limit = 20): array;

    /**
     * Updates queue item status to processing.
     *
     * @param int $id Queue item ID.
     * @return bool True on success.
     */
    public function markAsProcessing(int $id): bool;

    /**
     * Updates queue item status to sent.
     *
     * @param int $id Queue item ID.
     * @return bool True on success.
     */
    public function markAsSent(int $id): bool;

    /**
     * Updates queue item status to failed with error message.
     *
     * @param int    $id    Queue item ID.
     * @param string $error Error message description.
     * @return bool True on success.
     */
    public function markAsFailed(int $id, string $error): bool;

    /**
     * Resets zombie queue items stuck in processing status back to failed.
     *
     * @param int $timeoutSeconds Timeout threshold in seconds (default 300s = 5 min).
     * @return int Number of recovered zombie items.
     */
    public function resetStuckToFailed(int $timeoutSeconds = 300): int;

    /**
     * Records an outbound email message in emails table.
     *
     * @param array<string, mixed> $data Outbound email attributes.
     * @return int Inserted email record ID.
     */
    public function recordOutboundEmail(array $data): int;
}

