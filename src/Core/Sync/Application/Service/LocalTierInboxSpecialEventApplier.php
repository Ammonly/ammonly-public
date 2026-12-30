<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Infrastructure\Repository\SqlNewsletterSystemSyncRepository;
use App\Core\Sync\Vault\Infrastructure\Repository\SqlOnDemandInboxProjectionRepository;
use App\Core\Sync\Vault\Infrastructure\Repository\SqlPersistentVaultWriteBackRepository;
use App\Core\Sync\Vault\Infrastructure\Repository\SqlPublicProductFaqProjectorRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Logging\KsefSyncProgressLogger;
use PDO;
use App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailPasswordResultApplier;

/**
 * Coordinates specialized System-Plane inbox mutations (On-Demand Vault hydration projections,
 * lease status updates, PII-free public FAQ, shared resources, quote signatures, form submissions,
 * KSeF logs, and newsletter sync) for `LocalTierSyncOutboxInboxService`.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class LocalTierInboxSpecialEventApplier
{
    private const array VAULT_SPECIAL_MODULES = [
        'public_product_faq',
        'ephemeral_shared_resources',
        'ephemeral_lease_status',
        'ephemeral_hydration_projection',
        'ephemeral_form_submissions',
        'quote_sign_submission',
        'newsletter_subscribe_request',
        'newsletter_confirm_submission',
        'newsletter_unsubscribe_request',
        'newsletter_manage_submission',
        'inquiry_reply_submission',
        'webmail_password_change_result',
    ];

    private SqlOnDemandInboxProjectionRepository $projectionRepo;
    private SqlPersistentVaultWriteBackRepository $writeBackRepo;

    public function __construct(
        private PDO $pdo,
        ?SqlOnDemandInboxProjectionRepository $projectionRepo = null,
        ?SqlPersistentVaultWriteBackRepository $writeBackRepo = null,
    ) {
        $this->projectionRepo = $projectionRepo ?? new SqlOnDemandInboxProjectionRepository($this->pdo);
        $this->writeBackRepo = $writeBackRepo ?? new SqlPersistentVaultWriteBackRepository($this->pdo);
    }

    public static function isSpecialSyncableModule(AppTier $tier, string $moduleName): bool
    {
        return in_array($moduleName, ['newsletter', 'cms_newsletter'], true)
            || (in_array($moduleName, ['cms_forms', 'forms'], true) && $tier === AppTier::workspace())
            || ($moduleName === 'logs_ksef' && $tier->isControlPlane())
            || in_array($moduleName, self::VAULT_SPECIAL_MODULES, true);
    }

    public function recordExistsInCrudTable(AppTier $tier, string $moduleName, int $recordId): bool
    {
        return $this->projectionRepo->recordExistsInTable($tier, $moduleName, $recordId);
    }

    public function beginBatchScope(): void
    {
        $this->projectionRepo->beginBatchScope();
    }

    public function endBatchScope(): void
    {
        $this->projectionRepo->endBatchScope();
    }

    /** @param array<string, mixed> $payload */
    public function bindHydratedRecordToLeaseIfRequested(
        AppTier $tier,
        string $moduleName,
        ?int $localRecordId,
        array $payload,
    ): void {
        $leaseUuid = is_string($payload['_hydration_lease_uuid'] ?? null)
            ? trim($payload['_hydration_lease_uuid'])
            : '';
        if ($localRecordId === null || $localRecordId <= 0 || $leaseUuid === '') {
            return;
        }
        $expiresAt = is_string($payload['_ephemeral_expires_at'] ?? null)
            ? trim($payload['_ephemeral_expires_at'])
            : null;
        $this->projectionRepo->bindHydratedRecordToLease($tier, $moduleName, $localRecordId, $leaseUuid, $expiresAt);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{handled: bool, local_id: ?int}
     */
    public function tryApplySpecialMutation(
        AppTier $tier,
        string $moduleName,
        string $operation,
        ?int $targetRecordId,
        array $payload,
        bool $hasCrudService,
    ): array {
        $specialOutcome = null;
        if (in_array($moduleName, ['logs_ksef', 'ksef_sync_logs'], true) && $tier->isControlPlane()) {
            $ingestedId = KsefSyncProgressLogger::ingestOutboxLogToPanel($this->pdo, $payload);
            $specialOutcome = ['handled' => true, 'local_id' => $ingestedId > 0 ? $ingestedId : $targetRecordId];
        } elseif ($moduleName === 'webmail_password_change_result') {
            $appliedId = (new WebmailPasswordResultApplier($this->pdo))
                ->applyResult($tier, $payload);
            $specialOutcome = ['handled' => true, 'local_id' => $appliedId > 0 ? $appliedId : $targetRecordId];
        } elseif (
            in_array($moduleName, ['cms_newsletter', 'newsletter'], true)
            && ($tier->hasCapability('cms') || $tier->descriptor()->exposesGuestPlane() || !$hasCrudService)
        ) {
            $specialOutcome = [
                'handled'  => true,
                'local_id' => $this->mutateLocalNewsletterRecord($tier, $operation, $targetRecordId, $payload),
            ];
        }

        return $specialOutcome ?? $this->tryApplyVaultSpecialMutation($tier, $moduleName, $payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{handled: bool, local_id: ?int}
     */
    private function tryApplyVaultSpecialMutation(AppTier $tier, string $moduleName, array $payload): array
    {
        if (!in_array($moduleName, self::VAULT_SPECIAL_MODULES, true)) {
            return ['handled' => false, 'local_id' => null];
        }

        $localId = match ($moduleName) {
            'public_product_faq' =>
                (new SqlPublicProductFaqProjectorRepository($this->pdo))->upsertOnDemandFaqRecord($tier, $payload),
            'ephemeral_lease_status' =>
                $this->projectionRepo->applyLeaseStatusUpdate($tier, $payload),
            'ephemeral_shared_resources' =>
                $this->projectionRepo->upsertSharedResource($tier, $payload),
            'ephemeral_hydration_projection' =>
                $this->projectionRepo->upsertHydratedBusinessRecord($tier, $payload),
            'ephemeral_form_submissions' =>
                $this->writeBackRepo->applyPersistentFormSubmission($tier, $payload),
            'quote_sign_submission' =>
                $this->writeBackRepo->applyPersistentQuoteSignature($tier, $payload),
            'newsletter_subscribe_request' =>
                $this->writeBackRepo->extended()->applyNewsletterSubscribeRequest($tier, $payload),
            'newsletter_confirm_submission' =>
                $this->writeBackRepo->extended()->applyNewsletterConfirmSubmission($tier, $payload),
            'newsletter_unsubscribe_request' =>
                $this->writeBackRepo->extended()->applyNewsletterUnsubscribeLinkRequest($tier, $payload),
            'newsletter_manage_submission' =>
                $this->writeBackRepo->extended()->applyNewsletterManageSubmission($tier, $payload),
            default =>
                $this->writeBackRepo->applyPersistentInquiryReply($tier, $payload),
        };

        return ['handled' => true, 'local_id' => $localId];
    }

    /** @param array<string, mixed> $payload */
    private function mutateLocalNewsletterRecord(
        AppTier $tier,
        string $operation,
        ?int $targetRecordId,
        array $payload,
    ): ?int {
        $repo = new SqlNewsletterSystemSyncRepository($this->pdo);
        if ($operation === 'delete') {
            return $targetRecordId !== null
                ? $repo->upsertTierSubscription($tier, ['special_access' => 3], $targetRecordId)
                : null;
        }
        $id = $repo->upsertTierSubscription($tier, $payload, $targetRecordId);
        $resolved = $id > 0 ? $id : $targetRecordId;
        $this->bindHydratedRecordToLeaseIfRequested($tier, 'newsletter', $resolved, $payload);

        return $resolved;
    }
}
