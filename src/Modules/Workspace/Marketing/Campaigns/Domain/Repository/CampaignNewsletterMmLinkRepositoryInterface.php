<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Marketing\Campaigns\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract synchronizing manual M:M `campaigns <-> contacts` links and unlinks
 * with the `#145 Forms` GDPR consent evidence ledger.
 *
 * @package App\Modules\Workspace\Marketing\Campaigns\Domain\Repository
 */
interface CampaignNewsletterMmLinkRepositoryInterface
{
    /**
     * Loads campaign category, status, names, GDPR purpose/consent text, and `special_access`.
     *
     * @return array<string, mixed>|null
     */
    public function findCampaignById(string $campaignTable, int $campaignId): ?array;

    /**
     * Returns the latest non-`error` `submission_status` for `(contact_id, campaign_id)`, or `''` if none exists.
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
     * Appends an immutable `confirmed` consent event into the `#145 Forms` ledger table.
     *
     * @param array<string, mixed> $event
     */
    public function insertConfirmedNewsletterEvent(string $newsletterTable, array $event): void;

    /**
     * Appends an immutable `unsubscribed` consent withdrawal event into the `#145 Forms` ledger table.
     *
     * @param array<string, mixed> $event
     */
    public function insertUnsubscribedNewsletterEvent(string $newsletterTable, array $event): void;
}
