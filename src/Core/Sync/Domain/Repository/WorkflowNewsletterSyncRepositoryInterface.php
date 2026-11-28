<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for bidirectional Shop (`s_mod_newsletter_subscriptions`) <-> Panel <-> CRM
 * (`c_mod_newsletter_records`) category dictionary and subscription state synchronization.
 *
 * @package App\Core\Sync\Domain\Repository
 */
interface WorkflowNewsletterSyncRepositoryInterface
{
    public function canAccessTier(string $tier): bool;

    public function replicateCategoryPicklistToShop(): int;

    /** @return array<string, mixed>|null */
    public function findShopSubscriptionById(int $shopSubId): ?array;

    /** @return array<string, mixed>|null */
    public function findShopSubscriptionByEmail(string $email): ?array;

    /** @return array<string, mixed>|null */
    public function findCrmNewsletterById(int $crmRecordId): ?array;

    /** @return array<string, mixed>|null */
    public function findCrmNewsletterByEmail(string $email): ?array;

    /**
     * @return array{
     *     contact_id: ?int,
     *     company_id: ?int,
     *     partner_id: ?int,
     *     related_party_ref: ?string,
     *     first_name: string,
     *     last_name: string
     * }|null
     */
    public function resolveCrmPartnerAndContactByEmail(string $email): ?array;

    /** @param array<string, mixed> $payload */
    public function upsertCrmNewsletterRecord(array $payload, ?int $existingCrmId = null): int;

    /** @param array<string, mixed> $payload */
    public function upsertShopSubscriptionRecord(array $payload, ?int $existingShopId = null): int;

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
        string $errorMessage
    ): void;
}
