<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Domain\Service\CmsReviewWorkspacePayloadBuilder;
use App\Core\Sync\Infrastructure\Repository\SqlCmsCustomerSyncHelper;
use App\Core\Sync\Infrastructure\Repository\SqlCmsReviewSyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlCmsSalesSyncSchemaInspector;
use App\Core\Sync\Infrastructure\Repository\SqlSyncAuditRepository;
use App\Core\Sync\Infrastructure\Repository\SqlSyncIdentityMapRepository;
use PDO;
use PDOException;

/**
 * Bidirectional Storefront Product Reviews <-> CRM Marketing `#104 reviews` Synchronization Service.
 *
 * Replicates Storefront customer reviews into CRM for moderation and seller responses, and mirrors
 * CRM moderation decisions (`pending`, `approved`, `rejected`, `hidden`), `seller_reply`, and lifecycle
 * deletions back to Storefront inside `SyncExecutionContext` loop guards.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class CmsReviewWorkspaceSyncService
{
    private const string MOD_SHOP_REVIEWS = 'cms_reviews';
    private const string MOD_CRM_REVIEWS = 'reviews';

    private CmsSalesSyncAuditRecorder $auditRecorder;

    public function __construct(
        private SqlCmsReviewSyncRepository $repository,
        private SqlCmsSalesSyncSchemaInspector $schema,
        private WorkspaceIdentityResolverService $identityResolver,
        ?SyncIdentityMapRepositoryInterface $identityMap = null,
        ?SyncAuditRepositoryInterface $auditRepository = null,
        ?CmsSalesSyncAuditRecorder $auditRecorder = null,
        private CmsReviewWorkspacePayloadBuilder $payloadBuilder = new CmsReviewWorkspacePayloadBuilder(),
        private ?SyncOwnershipResolverService $ownershipResolver = null,
    ) {
        $this->auditRecorder = $auditRecorder ?? new CmsSalesSyncAuditRecorder($identityMap, $auditRepository);
    }

    public static function createFromPdo(PDO $pdo): self
    {
                $helper = new SqlCmsCustomerSyncHelper($pdo, null);
        $schema = new SqlCmsSalesSyncSchemaInspector($pdo, $helper);
        $identityMap = new SqlSyncIdentityMapRepository($pdo);

        return new self(
            new SqlCmsReviewSyncRepository($pdo, $schema),
            $schema,
            new WorkspaceIdentityResolverService($pdo, null, $identityMap),
            $identityMap,
            new SqlSyncAuditRepository($pdo),
            null,
            new CmsReviewWorkspacePayloadBuilder(),
            new SyncOwnershipResolverService($pdo)
        );
    }

    public function syncShopReviewToCrm(int $shopReviewId): ?int
    {
        $canSync = $shopReviewId > 0
            && !SyncExecutionContext::isSuppressed(self::MOD_SHOP_REVIEWS, $shopReviewId)
            && $this->repository->canAccessShop()
            && $this->repository->canAccessCrm();
        $shopReview = $canSync ? $this->repository->findShopReviewById($shopReviewId) : null;
        if ($shopReview === null) {
            return null;
        }

        $started = (int) round(microtime(true) * 1000);
        $crmReviewId = null;
        SyncExecutionContext::enter(self::MOD_SHOP_REVIEWS, $shopReviewId);
        try {
            $crmReviewId = $this->persistShopReviewToCrm($shopReview, $shopReviewId, $started);
        } catch (PDOException $e) {
            error_log('[CmsReviewWorkspaceSyncService] Shop -> CRM review sync failed: ' . $e->getMessage());
            $this->schema->enqueueRetryJob(
                'cms',
                'workspace',
                self::MOD_SHOP_REVIEWS,
                $shopReviewId,
                'update',
                $e->getMessage()
            );
        } finally {
            SyncExecutionContext::leave(self::MOD_SHOP_REVIEWS, $shopReviewId);
        }

        return $crmReviewId;
    }

    public function syncCrmReviewToShop(int $crmReviewId, string $operation = 'update'): bool
    {
        $canSync = $crmReviewId > 0
            && !SyncExecutionContext::isSuppressed(self::MOD_CRM_REVIEWS, $crmReviewId)
            && $this->repository->canAccessShop()
            && $this->repository->canAccessCrm();
        if (!$canSync) {
            return false;
        }

        $crmReview = $this->repository->findCrmReviewById($crmReviewId);
        $shopReviewId = $this->resolveTargetShopReviewId($crmReviewId, $crmReview);
        if ($shopReviewId === null && ($operation === 'delete' || $crmReview === null)) {
            return false;
        }

        return $this->applyCrmChangesToShop($crmReviewId, $shopReviewId, $crmReview, $operation);
    }

    /** @return array{shop_to_crm: int, crm_to_shop: int} */
    public function reconcileBatch(int $limit = 50): array
    {
        $synced = 0;
        foreach ($this->repository->findUnsyncedShopReviewIds($limit) as $shopId) {
            $synced += $this->syncShopReviewToCrm($shopId) !== null ? 1 : 0;
        }
        $crmToShop = 0;
        foreach ($this->repository->findLinkedCrmReviewIds($limit) as $crmId) {
            $crmToShop += $this->syncCrmReviewToShop($crmId, 'update') ? 1 : 0;
        }

        return ['shop_to_crm' => $synced, 'crm_to_shop' => $crmToShop];
    }

    /** @param array<string, mixed> $shopReview */
    private function persistShopReviewToCrm(array $shopReview, int $shopReviewId, int $started): ?int
    {
        $existingCrmId = $this->resolveExistingCrmId($shopReview, $shopReviewId);
        $existingCrm = $existingCrmId !== null ? $this->repository->findCrmReviewById($existingCrmId) : null;
        [$crmCompanyId, $crmContactId, $customerEmail] = $this->resolveCrmCustomerIdentity($shopReview);
        $resolvedOwn = $this->ownershipResolver?->resolveTargetOwnership(
            'cms',
            'workspace',
            self::MOD_SHOP_REVIEWS,
            self::MOD_CRM_REVIEWS,
            $shopReview,
            ['company_id' => $crmCompanyId, 'contact_id' => $crmContactId],
            $existingCrm
        );
        $ownerId = $resolvedOwn !== null ? $resolvedOwn['owner'] : $this->identityResolver->resolveDefaultOwnerId();
        $crmRefs = [
            'company_id' => $crmCompanyId,
            'contact_id' => $crmContactId,
            'product_id' => $this->schema->resolveCrmProductId(
                isset($shopReview['product_id']) ? (int) $shopReview['product_id'] : null
            ),
            'service_id' => $this->schema->resolveCrmServiceId(
                isset($shopReview['service_id']) ? (int) $shopReview['service_id'] : null
            ),
            'order_id'   => $this->schema->resolveCrmOrderId(
                isset($shopReview['order_id']) ? (int) $shopReview['order_id'] : null
            ),
            'email'      => $customerEmail,
        ];
        $payload = $this->payloadBuilder->buildCrmReviewPayload(
            $shopReview,
            $shopReviewId,
            $existingCrm,
            $crmRefs,
            $ownerId
        );
        if ($resolvedOwn !== null && $resolvedOwn['shared_with_json'] !== null) {
            $payload['shared_with'] = $resolvedOwn['shared_with_json'];
        }

        $crmId = $this->upsertCrmSuppressed($payload, $existingCrmId);
        if ($crmId <= 0) {
            return null;
        }
        if ($resolvedOwn !== null) {
            $this->ownershipResolver?->persistTargetSharedEmails(
                'workspace',
                self::MOD_CRM_REVIEWS,
                $crmId,
                $resolvedOwn['shared_with']
            );
        }
        $this->finalizeShopToCrmSync($shopReviewId, $crmId, $payload, $started);

        return $crmId;
    }

    /** @param array<string, mixed> $payload */
    private function upsertCrmSuppressed(array $payload, ?int $existingCrmId): int
    {
        if ($existingCrmId !== null && $existingCrmId > 0) {
            SyncExecutionContext::enter(self::MOD_CRM_REVIEWS, $existingCrmId);
        }
        try {
            return $this->repository->upsertCrmReview($payload, $existingCrmId);
        } finally {
            if ($existingCrmId !== null && $existingCrmId > 0) {
                SyncExecutionContext::leave(self::MOD_CRM_REVIEWS, $existingCrmId);
            }
        }
    }

    /** @param array<string, mixed> $payload */
    private function finalizeShopToCrmSync(int $shopReviewId, int $crmId, array $payload, int $started): void
    {
        $this->auditRecorder->recordCorrelation(
            self::MOD_SHOP_REVIEWS,
            $shopReviewId,
            self::MOD_CRM_REVIEWS,
            $crmId,
            $payload,
            'shop_to_crm'
        );
        $this->auditRecorder->recordAudit([
            'direction'        => 'shop_to_crm',
            'source_tier'      => 'cms',
            'target_tier'      => 'workspace',
            'module_name'      => self::MOD_SHOP_REVIEWS,
            'source_record_id' => $shopReviewId,
            'target_record_id' => $crmId,
            'http_method'      => 'POST',
            'endpoint_url'     => '/internal/sync/shop-reviews/' . $shopReviewId,
            'http_status'      => 200,
            'duration_ms'      => max(0, (int) round(microtime(true) * 1000) - $started),
            'request_payload'  => [
                'review_status' => $payload['review_status'] ?? CmsReviewWorkspacePayloadBuilder::STATUS_PENDING,
            ],
            'status'           => 'success',
        ]);
    }

    /** @param array<string, mixed>|null $crmReview */
    private function applyCrmChangesToShop(
        int $crmReviewId,
        ?int $shopReviewId,
        ?array $crmReview,
        string $operation,
    ): bool {
        $started = (int) round(microtime(true) * 1000);
        if ($shopReviewId === null && $crmReview !== null) {
            return $this->createManualCrmReviewOnShop($crmReviewId, $crmReview, $started);
        }
        if ($shopReviewId === null || $shopReviewId <= 0) {
            return false;
        }

        SyncExecutionContext::enter(self::MOD_SHOP_REVIEWS, $shopReviewId);
        $updated = false;
        try {
            $patch = $this->payloadBuilder->buildShopPatchFromCrm($crmReviewId, $crmReview, $operation);
            $this->repository->upsertShopReview($patch, $shopReviewId);
            $this->recordCrmToShopAudit($crmReviewId, $shopReviewId, $patch, $started);
            $updated = true;
        } catch (PDOException $e) {
            error_log('[CmsReviewWorkspaceSyncService] CRM -> Shop review sync failed: ' . $e->getMessage());
        } finally {
            SyncExecutionContext::leave(self::MOD_SHOP_REVIEWS, $shopReviewId);
        }

        return $updated;
    }

    /** @param array<string, mixed> $crmReview */
    private function createManualCrmReviewOnShop(int $crmReviewId, array $crmReview, int $started): bool
    {
        $shopProductId = $this->schema->resolveShopProductId(
            isset($crmReview['product_id']) ? (int) $crmReview['product_id'] : null
        );
        $shopServiceId = $this->schema->resolveShopServiceId(
            isset($crmReview['service_id']) ? (int) $crmReview['service_id'] : null
        );
        if (($shopProductId ?? 0) <= 0 && ($shopServiceId ?? 0) <= 0) {
            return false;
        }
        $patch = $this->payloadBuilder->buildShopPatchFromCrm($crmReviewId, $crmReview, 'create');
        $patch['product_id'] = $shopProductId;
        $patch['service_id'] = $shopServiceId;
        $verified = (int) ($crmReview['is_verified_purchase'] ?? 0) === 1 ? 1 : 0;
        $patch['verified_purchase'] = $verified;
        $patch['is_verified_buyer'] = $verified;

        $inserted = false;
        try {
            $newShopId = $this->repository->upsertShopReview($patch);
            if ($newShopId > 0) {
                $this->recordCrmToShopAudit($crmReviewId, $newShopId, $patch, $started);
                $inserted = true;
            }
        } catch (PDOException $e) {
            error_log('[CmsReviewWorkspaceSyncService] Manual CRM -> Shop review insert failed: ' . $e->getMessage());
        }

        return $inserted;
    }

    /** @param array<string, mixed> $patch */
    private function recordCrmToShopAudit(int $crmReviewId, int $shopReviewId, array $patch, int $started): void
    {
        $this->auditRecorder->recordCorrelation(
            self::MOD_SHOP_REVIEWS,
            $shopReviewId,
            self::MOD_CRM_REVIEWS,
            $crmReviewId,
            $patch,
            'crm_to_shop'
        );
        $this->auditRecorder->recordAudit([
            'direction'        => 'crm_to_shop',
            'source_tier'      => 'workspace',
            'target_tier'      => 'cms',
            'module_name'      => self::MOD_CRM_REVIEWS,
            'source_record_id' => $crmReviewId,
            'target_record_id' => $shopReviewId,
            'http_method'      => 'PATCH',
            'endpoint_url'     => '/internal/sync/reviews/' . $crmReviewId,
            'http_status'      => 200,
            'duration_ms'      => max(0, (int) round(microtime(true) * 1000) - $started),
            'diff_summary'     => [
                'status'      => $patch['status'] ?? null,
                'is_approved' => $patch['is_approved'] ?? 0,
            ],
            'status'           => 'success',
        ]);
    }

    /**
     * @param array<string, mixed> $shopReview
     * @return array{0: ?int, 1: ?int, 2: string}
     */
    private function resolveCrmCustomerIdentity(array $shopReview): array
    {
        $customerId = (int) ($shopReview['customer_id'] ?? 0);
        $user = $customerId > 0 ? $this->schema->findShopUserSummary($customerId) : null;
        $email = mb_strtolower(trim((string) ($user['email'] ?? '')));
        $first = trim((string) ($user['first_name'] ?? ''));
        $last = trim((string) ($user['last_name'] ?? ''));
        $phone = isset($user['phone']) ? (string) $user['phone'] : null;
        if ($email === '') {
            return [null, null, ''];
        }
        $resolved = (new CmsSalesIdentityBridge($this->schema, $this->identityResolver))->resolveCompanyAndContact(
            null,
            null,
            $first,
            $last,
            $email,
            $phone,
            $user
        );

        return [$resolved['workspace_company_id'], $resolved['workspace_contact_id'], $email];
    }

    /** @param array<string, mixed> $shopReview */
    private function resolveExistingCrmId(array $shopReview, int $shopReviewId): ?int
    {
        unset($shopReview);
        $mapped = $this->auditRecorder->resolveMappedTargetId(
            'cms',
            self::MOD_SHOP_REVIEWS,
            $shopReviewId,
            'workspace',
            self::MOD_CRM_REVIEWS
        );

        return $mapped ?? $this->repository->findCrmReviewIdByShopId($shopReviewId);
    }

    /** @param array<string, mixed>|null $crmReview */
    private function resolveTargetShopReviewId(int $crmReviewId, ?array $crmReview): ?int
    {
        unset($crmReview);
        $mapped = $this->auditRecorder->resolveMappedTargetId(
            'workspace',
            self::MOD_CRM_REVIEWS,
            $crmReviewId,
            'cms',
            self::MOD_SHOP_REVIEWS
        );

        return $mapped ?? $this->repository->findShopReviewIdByCrmId($crmReviewId);
    }
}
