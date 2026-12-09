<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Newsletter\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for independent Storefront Newsletter subscriptions, tokens,
 * consent audit logs, and local category picklist lookups (`s_*` tables exclusively).
 *
 * @package App\Modules\Shop\Newsletter\Domain\Repository
 */
interface ShopNewsletterRepositoryInterface
{
    /**
     * @return array<string, mixed>|null
     */
    public function findByEmail(string $email): ?array;

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array;

    /**
     * Creates a new subscription row and returns its primary key.
     *
     * @param array<string, mixed> $data
     */
    public function insertSubscription(array $data): int;

    /**
     * Updates mutable columns of an existing subscription row.
     *
     * @param array<string, mixed> $fields
     */
    public function updateSubscription(int $id, array $fields): void;

    /**
     * Revokes all unused tokens of a given purpose for the subscription.
     */
    public function revokeActiveTokens(int $subscriptionId, string $purpose, string $revokedAt): void;

    /**
     * Persists a SHA-256 hashed single-use verification token with optional deferred subscriber metadata.
     *
     * @param list<string>         $categories
     * @param array<string, mixed> $metadata
     */
    public function createToken(
        int $subscriptionId,
        string $purpose,
        string $tokenHash,
        array $categories,
        string $expiresAt,
        array $metadata = []
    ): int;

    /**
     * Looks up a token row joined with its subscription email/names/categories.
     *
     * @return array<string, mixed>|null
     */
    public function findTokenByHash(string $tokenHash, string $purpose): ?array;

    /**
     * Atomically marks an unused, non-revoked token as consumed.
     */
    public function markTokenUsed(int $tokenId, string $usedAt): bool;

    /**
     * Appends an immutable GDPR / PKE consent evidence record.
     *
     * @param array{
     *     subscription_id: int|null,
     *     email_hash: string,
     *     category_code: string,
     *     action: string,
     *     source: string,
     *     consent_label_snapshot?: string|null,
     *     consent_version?: string|null,
     *     ip_hash?: string|null,
     *     created_at?: string
     * } $entry
     */
    public function appendConsentLog(array $entry): void;

    /**
     * Fetches active newsletter category definitions from `s_core_picklist_value_records` (`picklist_id = 221`).
     *
     * @return array<string, array{code: string, label: string, is_default: bool, icon_class: string}>
     */
    public function fetchActiveCategories(): array;
}
