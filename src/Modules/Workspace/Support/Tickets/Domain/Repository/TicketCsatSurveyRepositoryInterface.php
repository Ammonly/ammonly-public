<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Support\Tickets\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure Domain persistence contract for Ticket CSAT survey token issuance, lookup, and single-use rating writes.
 */
interface TicketCsatSurveyRepositoryInterface
{
    public function ensureSurveyToken(string $tableName, int $ticketId, string $issuedAt): string;

    /** @return array<string, mixed>|null */
    public function findTicketRowByToken(string $tableName, string $cleanToken): ?array;

    public function resolveSurveyTtlDays(): int;

    public function recordSingleUseSubmission(
        string $tableName,
        int $ticketId,
        int $rating,
        ?string $comment,
        string $submittedAt,
    ): bool;
}
