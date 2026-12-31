<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Marketing\Campaigns\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Forms\Domain\Service\NewsletterPluginConsentSpecParser;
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
 * Keeps manual M:M `campaigns <-> contacts` links and unlinks bidirectionally synchronized
 * with the `#145 Forms` GDPR consent ledger (`t2_mod_form_submissions_records`).
 *
 * - Non-consent acquisition campaigns (e.g. LinkedIn, Google Ads without consent clause) link solely in M:M.
 * - Consent-tracked campaigns (`campaign_category = 'newsletter'` OR defining `processing_purpose` /
 *   `consent_text`) require `campaign_status = 'active'` (`special_access = 1`) for new M:M links,
 *   freeze `{campaign, purpose, consent_text, consent_version, granted}` in `#145 Forms` on link,
 *   and append an immutable `unsubscribed` withdrawal event on M:M unlink.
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
     * @param array<string, mixed> $campaignRow
     */
    public static function isConsentTrackedCampaign(array $campaignRow): bool
    {
        if (strtolower(trim((string) ($campaignRow['campaign_category'] ?? ''))) === 'newsletter') {
            return true;
        }

        return trim((string) ($campaignRow['consent_text'] ?? '')) !== ''
            || trim((string) ($campaignRow['processing_purpose'] ?? '')) !== '';
    }

    /**
     * Validates whether a manual M:M link is allowed and returns consent campaign details if a ledger
     * event must be written after pivot insertion.
     *
     * @return array{id: int, public_name: ?string, processing_purpose: string, consent_text: string}|null
     * @throws ValidationException When trying to add a participant to an inactive/closed consent campaign.
     */
    public function assertLinkAllowed(ModuleMetadata $campaignModule, int $campaignId): ?array
    {
        $row = $this->repository->findCampaignById($campaignModule->tableName, $campaignId);
        if (!is_array($row) || !self::isConsentTrackedCampaign($row)) {
            return null;
        }

        $status = strtolower(trim((string) ($row['campaign_status'] ?? '')));
        $access = (int) ($row['special_access'] ?? 0);
        if ($access !== 1 || $status !== 'active') {
            throw new ValidationException([
                'campaign_status' => 'Cannot subscribe contact to an inactive or closed consent campaign.',
            ]);
        }

        return $this->buildConsentCampaignDescriptor($row);
    }

    /**
     * Resolves consent campaign details before an M:M unlink (allowed even if the campaign was later closed).
     *
     * @return array{id: int, public_name: ?string, processing_purpose: string, consent_text: string}|null
     */
    public function resolveUnlinkTarget(ModuleMetadata $campaignModule, int $campaignId): ?array
    {
        $row = $this->repository->findCampaignById($campaignModule->tableName, $campaignId);
        if (!is_array($row) || !self::isConsentTrackedCampaign($row)) {
            return null;
        }

        return $this->buildConsentCampaignDescriptor($row);
    }

    /**
     * Appends a `confirmed` event row into `#145 Forms` if the contact's latest non-`error` state for
     * the campaign is not already `confirmed`.
     *
     * @param array{id: int, public_name: ?string, processing_purpose?: string, consent_text?: string} $consentCampaign
     */
    public function recordManualConfirmationIfNeeded(
        array $consentCampaign,
        ModuleMetadata $contactModule,
        int $contactId,
        ?PermissionContext $context = null,
    ): void {
        $this->appendManualConsentDecision($consentCampaign, $contactModule, $contactId, true, $context);
    }

    /**
     * Appends an `unsubscribed` withdrawal event into `#145 Forms` when a consent-tracked campaign is
     * unlinked from a contact in CRM and the latest recorded status is not already `unsubscribed`.
     *
     * @param array{id: int, public_name: ?string, processing_purpose?: string, consent_text?: string} $consentCampaign
     */
    public function recordManualUnsubscribeIfNeeded(
        array $consentCampaign,
        ModuleMetadata $contactModule,
        int $contactId,
        ?PermissionContext $context = null,
    ): void {
        $this->appendManualConsentDecision($consentCampaign, $contactModule, $contactId, false, $context);
    }

    /**
     * @param array{id: int, public_name: ?string, processing_purpose?: string, consent_text?: string} $campaign
     */
    private function appendManualConsentDecision(
        array $campaign,
        ModuleMetadata $contactModule,
        int $contactId,
        bool $granted,
        ?PermissionContext $context,
    ): void {
        $newsletterTable = $this->resolveNewsletterTableName();
        if ($newsletterTable === null) {
            return;
        }

        try {
            $latest = $this->repository->findLatestNonErrorNewsletterStatus(
                $newsletterTable,
                $contactId,
                $campaign['id']
            );
            $targetStatus = $granted ? 'confirmed' : 'unsubscribed';
            if ($latest === $targetStatus) {
                return;
            }

            $occurredAt = gmdate('Y-m-d H:i:s.u');
            $actorId = ($context !== null && $context->actorUserId > 0) ? $context->actorUserId : 1;
            $actorIp = ($context !== null && $context->actorIp !== '') ? substr($context->actorIp, 0, 45) : null;
            $locale = $this->repository->findContactLocale($contactModule->tableName, $contactId);
            $cmpLabel = (string) ($campaign['public_name'] ?? ('campaign_' . $campaign['id']));
            $frozen = NewsletterPluginConsentSpecParser::freezeDecision($cmpLabel, $campaign, $granted, $occurredAt);

            $event = [
                'event_uuid'           => MarketingRecordPayloadNormalizer::generateUuidV4(),
                'contact_id'           => $contactId,
                'campaign_id'          => $campaign['id'],
                'campaign_public_name' => $campaign['public_name'],
                'occurred_at'          => $occurredAt,
                'ip_address'           => $actorIp,
                'language_code'        => $locale,
                'actor_id'             => $actorId,
                'consent_version'      => $frozen['version'],
                'consents_json'        => $frozen['json'],
            ];

            if ($granted) {
                $this->repository->insertConfirmedNewsletterEvent($newsletterTable, $event);
            } else {
                $this->repository->insertUnsubscribedNewsletterEvent($newsletterTable, $event);
            }
        } catch (PDOException $e) {
            error_log('CampaignNewsletterMmLinkSynchronizer failed: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, public_name: ?string, processing_purpose: string, consent_text: string}
     */
    private function buildConsentCampaignDescriptor(array $row): array
    {
        $publicName = trim((string) ($row['public_name'] ?? ''));
        if ($publicName === '') {
            $publicName = trim((string) ($row['name'] ?? ''));
        }

        return [
            'id'                 => (int) $row['id'],
            'public_name'        => $publicName !== '' ? $publicName : null,
            'processing_purpose' => trim((string) ($row['processing_purpose'] ?? '')),
            'consent_text'       => trim((string) ($row['consent_text'] ?? '')),
        ];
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
