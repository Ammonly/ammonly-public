<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageDetailDto;

/**
 * Contract for Email Scanner and Metadata Matcher Service.
 *
 * Resolves CRM entities by prefix and email, resolves ownership from headers,
 * enforces multi-user co-ownership deduplication, and handles record ingestion.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Contract
 */
interface EmailScannerMatcherServiceInterface
{
    /**
     * Resolves CRM entities (ticket, contact, company) from subject, body, and email addresses.
     *
     * @param string        $subject   Email subject line.
     * @param string        $bodyText  Email text body.
     * @param string        $fromEmail Sender address.
     * @param array<string> $toEmails  Recipient addresses.
     * @return array{ticket_id: ?int, contact_id: ?int, company_id: ?int, module_prefix: ?string} Resolved entity IDs.
     */
    public function resolveEntities(
        string $subject,
        string $bodyText,
        string $fromEmail,
        array $toEmails
    ): array;

    /**
     * Resolves primary record owner, co-owners, and direction (inbound/outbound) from RFC headers.
     *
     * @param string        $fromEmail    Sender email address.
     * @param array<string> $toEmails     Primary recipient addresses.
     * @param array<string> $ccEmails     Carbon copy recipient addresses.
     * @param array<string> $bccEmails    Blind carbon copy recipient addresses.
     * @param int           $defaultOwner Fallback owner ID (e.g. mailbox owner or admin).
     * @return array{owner: int, co_owners: array<int>, direction: string, created_by: int} Ownership resolution.
     */
    public function resolveOwnership(
        string $fromEmail,
        array $toEmails,
        array $ccEmails,
        array $bccEmails,
        int $defaultOwner
    ): array;

    /**
     * Ingests a parsed email message with deduplication and workflow event triggering.
     *
     * @param UserMailbox        $mailbox Mailbox entity where message was found.
     * @param MailMessageDetailDto $detail  Parsed message payload.
     * @param bool                 $dryRun  Whether to simulate ingestion without database write.
     * @return array{status: string, email_id: ?int, owner: int, co_owners: array<int>, is_duplicate: bool}
     */
    public function processIngestion(
        UserMailbox $mailbox,
        MailMessageDetailDto $detail,
        bool $dryRun = false
    ): array;
}
