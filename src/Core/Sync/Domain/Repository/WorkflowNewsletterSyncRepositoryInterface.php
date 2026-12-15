<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for bidirectional Shop (`s_mod_newsletter_records`) <-> Panel <-> CRM
 * (`c_mod_newsletter_records`) `event_uuid` ledger and dictionary synchronization.
 */
interface WorkflowNewsletterSyncRepositoryInterface
{
    public function canAccessTier(string $tier): bool;

    public function replicateCategoryPicklistToShop(): int;

    /** @return array<string, mixed>|null */
    public function findShopEventById(int $shopEventId): ?array;

    /** @return array<string, mixed>|null */
    public function findShopEventByUuid(string $eventUuid): ?array;

    /** @return array<string, mixed>|null */
    public function findCrmEventById(int $crmEventId): ?array;

    /** @return array<string, mixed>|null */
    public function findCrmEventByUuid(string $eventUuid): ?array;

    /** @param array<string, mixed> $payload */
    public function upsertCrmEvent(array $payload, ?int $existingCrmId = null): int;

    /** @param array<string, mixed> $payload */
    public function upsertShopEvent(array $payload, ?int $existingShopId = null): int;

    /** @return list<int> */
    public function findShopSubscriptionIdsForReconciliation(int $limit = 100): array;

    /** @return list<int> */
    public function findCrmNewsletterIdsForReconciliation(int $limit = 100): array;

    public function enqueueRetryJob(
        string $sourceTier,
        string $targetTier,
        string $moduleName,
        int $sourceRecordId,
        string $operation,
        string $errorMessage,
    ): void;
}
