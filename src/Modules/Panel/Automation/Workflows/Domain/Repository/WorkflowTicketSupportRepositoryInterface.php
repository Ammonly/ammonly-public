<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for workflow ticket prefix matching, pending timers, locking, round-robin, and comments.
 *
 * @package App\Modules\Panel\Automation\Workflows\Domain\Repository
 */
interface WorkflowTicketSupportRepositoryInterface
{
    /**
     * Lists active numbering prefixes configured for the given module machine name.
     *
     * @return list<string>
     */
    public function findActivePrefixesForModule(string $moduleName): array;

    /**
     * Finds an active ticket ID by ticket number and optionally associates an incoming email record with it.
     */
    public function resolveAndLinkTicketByNumber(string $ticketNo, ?int $emailRecordId, string $updatedAt): ?int;

    /**
     * Updates a ticket's pending reminder status and due timestamp.
     */
    public function schedulePendingTimer(int $ticketId, string $pendingStatus, string $pendingUntil): void;

    /**
     * Updates explicit lock state metadata on a ticket record.
     */
    public function setTicketLockState(int $ticketId, bool $locked, ?int $lockedBy, ?string $lockedAt): void;

    /**
     * Assigns the ticket to the active non-system user with the fewest open tickets and returns the assigned user ID.
     */
    public function assignLeastLoadedAgent(int $ticketId): ?int;

    /**
     * Persists a sanitized workflow comment linked to the target module record.
     */
    public function appendSanitizedComment(
        string $targetModule,
        int $targetRecordId,
        int $actorUserId,
        string $sanitizedBody,
    ): void;

    /**
     * Links an email reply to the ticket, wakes pending statuses to `in_progress`, and reports full-SLA column support.
     */
    public function reopenTicketFromCustomerReply(int $ticketId, int $emailRecordId, string $updatedAt): bool;
}
