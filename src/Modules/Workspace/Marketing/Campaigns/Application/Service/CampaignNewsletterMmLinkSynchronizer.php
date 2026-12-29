<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Marketing\Campaigns\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Service\Support\MarketingRecordPayloadNormalizer;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Marketing\Campaigns\Domain\Repository\CampaignNewsletterMmLinkRepositoryInterface;
use App\Modules\Workspace\Marketing\Campaigns\Infrastructure\Repository\SqlCampaignNewsletterMmLinkRepository;
use Exception;
use PDO;
use PDOException;

/**
 * Keeps manual M:M `campaigns <-> contacts` links synchronized with the `#95 Newsletter` consent ledger.
 *
 * - Non-`newsletter` campaigns (e.g. LinkedIn, Google Ads, Phone, Webinar) link solely in M:M.
 * - `newsletter`-category campaigns require `campaign_status = 'active'` (`special_access = 1`) for new
 *   manual M:M participant assignments and automatically record a `confirmed` consent event in `#95 Newsletter`
 *   when the contact's latest effective state for that campaign is not already `confirmed`.
 */
final readonly class CampaignNewsletterMmLinkSynchronizer
{
    private CampaignNewsletterMmLinkRepositoryInterface $repository;

    public function __construct(
        PDO $pdo,
        private MetadataRepositoryInterface $metadata,
        ?CampaignNewsletterMmLinkRepositoryInterface $repository = null,
    ) {
        $this->repository = $repository ?? new SqlCampaignNewsletterMmLinkRepository($pdo);
    }

    /**
     * Resolves `(campaignModule, campaignId, contactModule, contactId)` when the M:M operation connects
     * `campaigns` and `contacts` in either direction, or returns `null` for unrelated M:M relations.
     *
     * @return array{
     *     campaign_module: ModuleMetadata,
     *     campaign_id: int,
     *     contact_module: ModuleMetadata,
     *     contact_id: int
     * }|null
     */
    public function matchCampaignContactPair(
        ModuleMetadata $sourceModule,
        int $sourceRecordId,
        ModuleMetadata $targetModule,
        int $targetRecordId,
    ): ?array {
        if ($sourceModule->name === 'campaigns' && $targetModule->name === 'contacts') {
            return [
                'campaign_module' => $sourceModule,
                'campaign_id'     => $sourceRecordId,
                'contact_module'  => $targetModule,
                'contact_id'      => $targetRecordId,
            ];
        }
        if ($sourceModule->name === 'contacts' && $targetModule->name === 'campaigns') {
            return [
                'campaign_module' => $targetModule,
                'campaign_id'     => $targetRecordId,
                'contact_module'  => $sourceModule,
                'contact_id'      => $sourceRecordId,
            ];
        }

        return null;
    }

    /**
     * Validates whether a manual M:M link is allowed and returns newsletter campaign details if a ledger
     * event must be written after pivot insertion.
     *
     * @return array{id: int, public_name: ?string}|null
     * @throws ValidationException When trying to add a participant to an inactive/closed newsletter campaign.
     */
    public function assertLinkAllowed(ModuleMetadata $campaignModule, int $campaignId): ?array
    {
        $row = $this->repository->findCampaignById($campaignModule->tableName, $campaignId);
        if (!is_array($row) || strtolower(trim((string) ($row['campaign_category'] ?? ''))) !== 'newsletter') {
            return null;
        }

        $status = strtolower(trim((string) ($row['campaign_status'] ?? '')));
        $access = (int) ($row['special_access'] ?? 0);
        if ($access !== 1 || $status !== 'active') {
            throw new ValidationException([
                'campaign_status' => 'Cannot subscribe contact to an inactive or closed newsletter campaign.',
            ]);
        }

        $publicName = trim((string) ($row['public_name'] ?? ''));
        if ($publicName === '') {
            $publicName = trim((string) ($row['name'] ?? ''));
        }

        return [
            'id'          => (int) $row['id'],
            'public_name' => $publicName !== '' ? $publicName : null,
        ];
    }

    /**
     * Appends a `confirmed` event row into `#95 Newsletter` if the contact's latest non-`error` state for
     * the campaign is not already `confirmed`.
     *
     * @param array{id: int, public_name: ?string} $newsletterCampaign
     */
    public function recordManualConfirmationIfNeeded(
        array $newsletterCampaign,
        ModuleMetadata $contactModule,
        int $contactId,
        ?PermissionContext $context = null,
    ): void {
        $newsletterTable = $this->resolveNewsletterTableName();
        if ($newsletterTable === null) {
            return;
        }

        try {
            $latest = $this->repository->findLatestNonErrorNewsletterStatus(
                $newsletterTable,
                $contactId,
                $newsletterCampaign['id']
            );
            if ($latest === 'confirmed') {
                return;
            }

            $actorId = ($context !== null && $context->actorUserId > 0) ? $context->actorUserId : 1;
            $actorIp = ($context !== null && $context->actorIp !== '') ? substr($context->actorIp, 0, 45) : null;
            $locale = $this->repository->findContactLocale($contactModule->tableName, $contactId);

            $this->repository->insertConfirmedNewsletterEvent($newsletterTable, [
                'event_uuid'           => MarketingRecordPayloadNormalizer::generateUuidV4(),
                'contact_id'           => $contactId,
                'campaign_id'          => $newsletterCampaign['id'],
                'campaign_public_name' => $newsletterCampaign['public_name'],
                'occurred_at'          => gmdate('Y-m-d H:i:s.u'),
                'ip_address'           => $actorIp,
                'language_code'        => $locale,
                'actor_id'             => $actorId,
            ]);
        } catch (PDOException $e) {
            error_log('CampaignNewsletterMmLinkSynchronizer failed: ' . $e->getMessage());
        }
    }

    private function resolveNewsletterTableName(): ?string
    {
        try {
            $mod = $this->metadata->findModule('forms');
            if ($mod->tableName !== '' && SqlIdentifierValidator::isValid($mod->tableName)) {
                return $mod->tableName;
            }
        } catch (Exception $e) {
            error_log('Forms module lookup fallback: ' . $e->getMessage());
        }
        $fallback = AppTier::workspace()->moduleTable('form_submissions');

        return SqlIdentifierValidator::isValid($fallback) ? $fallback : null;
    }
}
