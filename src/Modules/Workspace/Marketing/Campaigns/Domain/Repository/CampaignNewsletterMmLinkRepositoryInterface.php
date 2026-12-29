<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Marketing\Campaigns\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract synchronizing manual M:M `campaigns <-> contacts` links with the `#95 Newsletter` ledger.
 *
 * @package App\Modules\Workspace\Marketing\Campaigns\Domain\Repository
 */
interface CampaignNewsletterMmLinkRepositoryInterface
{
    /**
     * Loads campaign category, status, names, and `special_access` from the campaign table.
     *
     * @return array<string, mixed>|null
     */
    public function findCampaignById(string $campaignTable, int $campaignId): ?array;

    /**
     * Returns the latest non-`error` `newsletter_status` for `(contact_id, campaign_id)`, or `''` if none exists.
     */
    public function findLatestNonErrorNewsletterStatus(
        string $newsletterTable,
        int $contactId,
        int $campaignId,
    ): string;

    /**
     * Resolves the contact's preferred locale (`en` fallback) from the contact table.
     */
    public function findContactLocale(string $contactTable, int $contactId): string;

    /**
     * Appends an immutable `confirmed` consent event into the `#95 Newsletter` ledger table.
     *
     * @param array{
     *     event_uuid: string,
     *     contact_id: int,
     *     campaign_id: int,
     *     campaign_public_name: ?string,
     *     occurred_at: string,
     *     ip_address: ?string,
     *     language_code: string,
     *     actor_id: int
     * } $event
     */
    public function insertConfirmedNewsletterEvent(string $newsletterTable, array $event): void;
}
