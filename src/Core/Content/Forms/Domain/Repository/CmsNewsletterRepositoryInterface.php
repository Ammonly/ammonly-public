<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Forms\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for the Storefront Newsletter CRUD event ledger (`s_mod_newsletter_records`,
 * per-user `owner` isolated) and decoupled single-use verification tokens (`s_mod_newsletter_tokens`).
 *
 * @package App\Core\Content\Forms\Domain\Repository
 */
interface CmsNewsletterRepositoryInterface
{
    /**
     * Appends an immutable newsletter consent event row (or returns existing ID if `event_uuid` already exists).
     *
     * @param array<string, mixed> $event
     */
    public function appendEvent(array $event): int;

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array;

    /**
     * @return array<string, mixed>|null
     */
    public function findByEventUuid(string $eventUuid): ?array;

    /**
     * Returns the latest non-error event (`occurred_at DESC, id DESC`) per `campaign_public_name`
     * for `$email` where `special_access = 1`.
     *
     * When `$strictOwnerUserId > 1`, enforces `(owner = :uid OR owner = 1)` so records owned by
     * another authenticated user (`owner > 1`) are never exposed across accounts.
     *
     * @return array<string, array<string, mixed>>
     */
    public function findLatestEffectiveEventsByEmail(string $email, ?int $strictOwnerUserId = null): array;

    /**
     * Returns `true` when any event row for `$email` has been administratively blocked (`special_access = 0`).
     */
    public function hasBlockedEventsForEmail(string $email): bool;

    /**
     * Resolves an active Shop user ID (`s_mod_users_records.id`) matching `$email`, or `null` when unlinked.
     */
    public function resolveVerifiedShopUserIdByEmail(string $email): ?int;

    /**
     * Assigns `owner = $userId` to unlinked (`owner = 1`) events matching `$email` after verified user action.
     */
    public function claimUnlinkedEventsForUser(string $email, int $userId): void;

    /**
     * Persists a SHA-256 hashed single-use DOI or Unsubscribe verification token.
     *
     * @param array{
     *     email: string,
     *     first_name?: string,
     *     last_name?: string|null,
     *     contact_payload?: array<string, mixed>|string|null,
     *     purpose: string,
     *     token_hash: string,
     *     campaigns: list<string>,
     *     metadata?: array<string, mixed>,
     *     owner_user_id?: int|null,
     *     expires_at: string
     * } $tokenData
     */
    public function createToken(array $tokenData): int;

    /**
     * @return array<string, mixed>|null
     */
    public function findTokenByHash(string $tokenHash, string $purpose): ?array;

    /**
     * Atomically marks an unused, non-revoked token as consumed.
     */
    public function markTokenUsed(int $tokenId, string $usedAt): bool;

    /**
     * Revokes all unused tokens of a given purpose for `$email`.
     */
    public function revokeActiveTokensByEmail(string $email, string $purpose, string $revokedAt): void;

    /**
     * Counts unexpired, unused, non-revoked tokens for `$email` and `$purpose`.
     */
    public function countOpenTokensByEmail(string $email, string $purpose, string $now): int;

    /**
     * Returns the latest `created_at` timestamp of a verification token issued for `$email` (for cooldown checks).
     */
    public function findLatestTokenCreatedAt(string $email, ?string $purpose = null): ?string;

    /**
     * Fetches allowed public campaign names configured across Shop widgets, settings, and recorded events.
     *
     * @return array<string, array{
     *     code: string,
     *     label: string,
     *     is_default: bool,
     *     icon_class: string,
     *     purpose?: string,
     *     consent_text?: string,
     *     consent_version?: string,
     *     required?: bool
     * }>
     */
    public function fetchAllowedCampaignCatalog(): array;
}
