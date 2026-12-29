<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageDetailDto;

/**
 * Domain repository contract for `{prefix}mod_emails_records` and polymorphic entity associations.
 */
interface EmailAssociationRepositoryInterface
{
    public function findExistingEmailId(
        int $mailboxId,
        ?string $msgId,
        string $fromEmail,
        string $subject,
        ?int $ownerId = null,
    ): ?int;

    /** @return array<string, mixed>|null */
    public function loadAssociationRow(int $emailRecordId, ?int $mailboxId = null, ?int $ownerId = null): ?array;

    public function updateRelationColumn(
        int $emailRecordId,
        string $column,
        int $recordId,
        ?int $mailboxId = null,
        ?int $ownerId = null,
    ): void;

    public function syncPolymorphicSlot(
        int $emailRecordId,
        string $slotKey,
        ?string $targetModule,
        ?int $targetRecordId,
        ?int $mailboxId = null,
        ?int $ownerId = null,
    ): void;

    /** @return array<string, mixed>|null */
    public function fetchGenericTargetSummary(string $targetModule, int $recordId, string $uiType): ?array;

    public function executeUnlink(
        int $emailId,
        string $relationType,
        ?int $mailboxId = null,
        ?int $ownerId = null,
    ): void;

    /** @param array<string, mixed> $crmContext */
    public function persistAssociations(
        ?int $existingId,
        int $mailboxId,
        MailMessageDetailDto $detail,
        array $crmContext,
        int $userId,
    ): int;
}
