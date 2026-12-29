<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for inbound email deduplication, message record insertion,
 * and active internal user/mailbox ownership resolution.
 */
interface EmailScannerMatchRepositoryInterface
{
    /**
     * Checks whether an email was already imported by RFC 822 Message-ID or bounded content hash window.
     *
     * @return array{id: int, owner: int}|null
     */
    public function findExistingImportedEmail(
        int $mailboxId,
        ?string $messageId,
        string $fromEmail,
        string $subject,
        string $bodyText,
        int $dedupWindowMinutes,
    ): ?array;

    /**
     * Inserts a newly ingested email row into `{prefix}mod_emails_records`.
     *
     * @param array<string, mixed> $record
     */
    public function insertImportedEmail(array $record): int;

    /**
     * Loads map of lowercase active internal user email addresses to user primary keys.
     *
     * @param array<string>|null $filterEmails
     * @return array<string, int>
     */
    public function loadActiveUserEmailMap(?array $filterEmails = null): array;

    /**
     * Resolves distinct owner user IDs for active mailboxes matching the given lowercase email addresses.
     *
     * @param array<string> $cleanEmails
     * @return array<int>
     */
    public function findActiveMailboxOwnersByEmails(array $cleanEmails, int $fallbackOwner): array;
}
