<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Leads\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for standalone Storefront B2B Lead & Partner Submissions (`shop_leads`).
 *
 * @package App\Modules\Shop\Leads\Domain\Repository
 */
interface ShopLeadSubmissionRepositoryInterface
{
    /**
     * Atomically stores a validated lead row in `lead_submissions` and enqueues a local outbox event.
     *
     * @param array<string, mixed> $record
     * @return array{lead_id: int, event_uuid: string}
     */
    public function insertSubmissionWithOutbox(array $record): array;

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $leadId): ?array;

    public function markSyncOutcomeByEventUuid(string $eventUuid, string $syncStatus): int;
}
