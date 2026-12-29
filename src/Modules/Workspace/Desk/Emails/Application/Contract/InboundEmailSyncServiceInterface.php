<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;

/**
 * Inbound Email Synchronization Service Contract.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Contract
 */
interface InboundEmailSyncServiceInterface
{
    /**
     * Synchronizes active inbound mailboxes and imports new messages with metadata deduplication.
     *
     * @param string|null $targetMailboxEmail Optional specific mailbox email address to filter.
     * @param int|null    $limit              Maximum messages per mailbox (resolves `#8` setting when null).
     * @param bool        $dryRun             Whether to run simulation without database changes.
     * @param int|null    $days               Maximum message age in days (0 for no limit, `#8` setting when null).
     * @return array{mailboxes_checked: int, emails_imported: int, duplicates_merged: int, errors: array<string>}
     */
    public function syncInboundMailboxes(
        ?string $targetMailboxEmail = null,
        ?int $limit = null,
        bool $dryRun = false,
        ?int $days = null
    ): array;

    /**
     * @return array<UserMailbox>
     */
    public function findInboundMailboxes(?string $filterEmail = null): array;
}
