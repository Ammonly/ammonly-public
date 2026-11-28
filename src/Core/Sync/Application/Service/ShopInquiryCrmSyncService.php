<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Domain\Service\ShopInquiryCrmPayloadBuilder;
use App\Core\Sync\Infrastructure\Repository\PanelShopTierConnectionPool;
use App\Core\Sync\Infrastructure\Repository\SqlShopCustomerSyncHelper;
use App\Core\Sync\Infrastructure\Repository\SqlShopInquirySyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlShopSalesSyncSchemaInspector;
use App\Core\Sync\Infrastructure\Repository\SqlSyncAuditRepository;
use App\Core\Sync\Infrastructure\Repository\SqlSyncIdentityMapRepository;
use App\Modules\User\Inquiries\Application\Service\InquirySyncNotifierInterface;
use PDO;
use PDOException;

/**
 * Bidirectional Shop Product Inquiry <-> CRM Inquiries Synchronization Service.
 *
 * Syncs Shop inquiry headers & thread messages to CRM `c_mod_inquiries_records` (resolving Contacts/Companies),
 * mirrors CRM agent replies (excluding `is_internal = 1`) and FAQ state back to Shop inside loop guards.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class ShopInquiryCrmSyncService implements InquirySyncNotifierInterface
{
    private ShopSalesSyncAuditRecorder $auditRecorder;

    public function __construct(
        private SqlShopInquirySyncRepository $repository,
        private SqlShopSalesSyncSchemaInspector $schema,
        private CrmIdentityResolverService $identityResolver,
        ?SyncIdentityMapRepositoryInterface $identityMap = null,
        ?SyncAuditRepositoryInterface $auditRepository = null,
        ?ShopSalesSyncAuditRecorder $auditRecorder = null,
        private ShopInquiryCrmPayloadBuilder $payloadBuilder = new ShopInquiryCrmPayloadBuilder(),
        private ?SyncOwnershipResolverService $ownershipResolver = null,
    ) {
        $this->auditRecorder = $auditRecorder ?? new ShopSalesSyncAuditRecorder($identityMap, $auditRepository);
    }

    public static function createFromPdo(PDO $pdo): self
    {
        $pool = PanelShopTierConnectionPool::fromEnvironment($pdo);
        $helper = new SqlShopCustomerSyncHelper($pdo, null, $pool);
        $schema = new SqlShopSalesSyncSchemaInspector($pdo, $helper, $pool);
        $identityMap = new SqlSyncIdentityMapRepository($pool->panel());

        return new self(
            new SqlShopInquirySyncRepository($pool->shop(), $schema),
            $schema,
            new CrmIdentityResolverService($pool->crm(), null, $identityMap),
            $identityMap,
            new SqlSyncAuditRepository($pool->panel()),
            null,
            new ShopInquiryCrmPayloadBuilder(),
            new SyncOwnershipResolverService($pool->crm())
        );
    }

    public function notifyInquiryUpdated(int $crmInquiryId, ?int $crmMessageId = null): void
    {
        unset($crmMessageId);
        $this->syncCrmInquiryToShop($crmInquiryId, 'update');
    }

    public function syncShopInquiryToCrm(int $shopChatId): ?int
    {
        $canSync = $shopChatId > 0
            && !SyncExecutionContext::isSuppressed('shop_inquiries', $shopChatId)
            && $this->repository->canAccessShop()
            && $this->repository->canAccessCrm();
        $shopChat = $canSync ? $this->repository->findShopChatById($shopChatId) : null;
        if ($shopChat === null) {
            return null;
        }

        $started = (int) round(microtime(true) * 1000);
        $crmInquiryId = null;
        SyncExecutionContext::enter('shop_inquiries', $shopChatId);
        try {
            $crmInquiryId = $this->persistShopInquiryToCrm($shopChat, $shopChatId, $started);
        } catch (PDOException $e) {
            error_log('[ShopInquiryCrmSyncService] Shop -> CRM inquiry sync failed: ' . $e->getMessage());
            $this->schema->enqueueRetryJob(
                'shop',
                'crm',
                'shop_inquiries',
                $shopChatId,
                'update',
                $e->getMessage()
            );
        } finally {
            SyncExecutionContext::leave('shop_inquiries', $shopChatId);
        }

        return $crmInquiryId;
    }

    public function syncCrmInquiryToShop(int $crmInquiryId, string $operation = 'update'): bool
    {
        if (
            $crmInquiryId <= 0
            || SyncExecutionContext::isSuppressed('inquiries', $crmInquiryId)
            || !$this->repository->canAccessShop()
            || !$this->repository->canAccessCrm()
        ) {
            return false;
        }

        $crmInquiry = $this->repository->findCrmInquiryById($crmInquiryId);
        $shopChatId = $this->resolveTargetShopChatId($crmInquiryId, $crmInquiry);
        if ($shopChatId === null || $shopChatId <= 0) {
            return false;
        }

        return $this->applyCrmChangesToShop($crmInquiryId, $shopChatId, $crmInquiry, $operation);
    }

    public function syncCrmMessageById(int $crmMessageId): bool
    {
        $crmInquiryId = $this->repository->findCrmInquiryIdByMessageId($crmMessageId);

        return $crmInquiryId !== null && $this->syncCrmInquiryToShop($crmInquiryId, 'update');
    }

    /** @return array{shop_to_crm: int, crm_to_shop?: int} */
    public function reconcileBatch(int $limit = 50): array
    {
        $synced = 0;
        foreach ($this->repository->findUnsyncedShopChatIds($limit) as $shopId) {
            $synced += $this->syncShopInquiryToCrm($shopId) !== null ? 1 : 0;
        }
        $crmToShop = 0;
        foreach ($this->repository->findLinkedCrmInquiryIds($limit) as $crmId) {
            $crmToShop += $this->syncCrmInquiryToShop($crmId, 'update') ? 1 : 0;
        }

        return ['shop_to_crm' => $synced, 'crm_to_shop' => $crmToShop];
    }

    /** @param array<string, mixed> $shopChat */
    private function persistShopInquiryToCrm(array $shopChat, int $shopChatId, int $started): ?int
    {
        $existingCrmId = $this->resolveExistingCrmId($shopChat, $shopChatId);
        $existingCrm = $existingCrmId !== null ? $this->repository->findCrmInquiryById($existingCrmId) : null;
        $messages = $this->repository->fetchShopChatMessages($shopChatId);
        [$crmCompanyId, $crmContactId] = $this->resolveCrmIdentity($shopChat);
        $crmProductId = $this->schema->resolveCrmProductId(
            isset($shopChat['product_id']) ? (int) $shopChat['product_id'] : null
        );

        $resolvedOwn = $this->ownershipResolver?->resolveTargetOwnership(
            'shop', 'crm', 'shop_inquiries', 'inquiries', $shopChat,
            ['company_id' => $crmCompanyId, 'contact_id' => $crmContactId],
            $existingCrm
        );
        $ownerId = $resolvedOwn !== null ? $resolvedOwn['owner'] : $this->identityResolver->resolveDefaultOwnerId();
        $header = $this->payloadBuilder->buildHeaderPayload(
            $shopChat,
            $shopChatId,
            $messages,
            ['company_id' => $crmCompanyId, 'contact_id' => $crmContactId, 'product_id' => $crmProductId],
            $ownerId,
            $existingCrm
        );
        if ($resolvedOwn !== null && $resolvedOwn['shared_with_json'] !== null) {
            $header['shared_with'] = $resolvedOwn['shared_with_json'];
        }
        $crmId = $this->upsertCrmSuppressed($header, $existingCrmId);
        if ($crmId <= 0) {
            return null;
        }
        if ($resolvedOwn !== null) {
            $this->ownershipResolver?->persistTargetSharedEmails(
                'crm', 'inquiries', $crmId, $resolvedOwn['shared_with']
            );
        }

        $this->finalizeShopToCrmSync(
            $shopChatId,
            $crmId,
            $crmCompanyId,
            $crmContactId,
            $messages,
            $header,
            $started
        );

        return $crmId;
    }

    /** @param array<string, mixed> $header */
    private function upsertCrmSuppressed(array $header, ?int $existingCrmId): int
    {
        if ($existingCrmId !== null && $existingCrmId > 0) {
            SyncExecutionContext::enter('inquiries', $existingCrmId);
        }
        try {
            return $this->repository->upsertCrmInquiryHeader($header, $existingCrmId);
        } finally {
            if ($existingCrmId !== null && $existingCrmId > 0) {
                SyncExecutionContext::leave('inquiries', $existingCrmId);
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed>       $header
     */
    private function finalizeShopToCrmSync(
        int $shopChatId,
        int $crmId,
        ?int $crmCompanyId,
        ?int $crmContactId,
        array $messages,
        array $header,
        int $started,
    ): void {
        SyncExecutionContext::enter('inquiries', $crmId);
        try {
            foreach ($messages as $msg) {
                $this->repository->syncShopMessageToCrm($crmId, $msg);
            }
        } finally {
            SyncExecutionContext::leave('inquiries', $crmId);
        }

        $shopPatch = ['crm_inquiry_id' => $crmId, 'inquiry_number' => $header['inquiry_number']];
        if ($crmContactId !== null) {
            $shopPatch['crm_contact_id'] = $crmContactId;
        }
        if ($crmCompanyId !== null) {
            $shopPatch['crm_company_id'] = $crmCompanyId;
        }
        $this->repository->updateShopChatHeader($shopChatId, $shopPatch);
        $this->auditRecorder->recordCorrelation(
            'shop_inquiries', $shopChatId, 'inquiries', $crmId, $header, 'shop_to_crm'
        );
        $this->auditRecorder->recordAudit([
            'direction'        => 'shop_to_crm',
            'source_tier'      => 'shop',
            'target_tier'      => 'crm',
            'module_name'      => 'shop_inquiries',
            'source_record_id' => $shopChatId,
            'target_record_id' => $crmId,
            'http_method'      => 'POST',
            'endpoint_url'     => '/internal/sync/shop-inquiries/' . $shopChatId,
            'http_status'      => 200,
            'duration_ms'      => max(0, (int) round(microtime(true) * 1000) - $started),
            'request_payload'  => ['messages_count' => count($messages)],
            'status'           => 'success',
        ]);
    }

    /** @param array<string, mixed>|null $crmInquiry */
    private function applyCrmChangesToShop(
        int $crmInquiryId,
        int $shopChatId,
        ?array $crmInquiry,
        string $operation
    ): bool {
        $started = (int) round(microtime(true) * 1000);
        SyncExecutionContext::enter('shop_inquiries', $shopChatId);
        try {
            $replicated = 0;
            $patch = ['crm_inquiry_id' => $crmInquiryId];
            if ($operation === 'delete' || ($crmInquiry !== null && (int) ($crmInquiry['special_access'] ?? 1) === 3)) {
                $patch['special_access'] = 3;
                $patch['status'] = 'closed';
            } elseif ($crmInquiry !== null) {
                $patch['status'] = $this->payloadBuilder->mapCrmStatusToShop(
                    (string) ($crmInquiry['inquiry_status'] ?? 'new')
                );
                $patch['is_public_faq'] = (int) ($crmInquiry['is_public_faq'] ?? 0);
                if (!empty($crmInquiry['inquiry_number'])) {
                    $patch['inquiry_number'] = (string) $crmInquiry['inquiry_number'];
                }
                $replicated = $this->repository->syncPublicCrmMessagesToShop($crmInquiryId, $shopChatId);
                if ($replicated > 0) {
                    $patch['last_message_at'] = gmdate('Y-m-d H:i:s');
                }
            }
            $this->repository->updateShopChatHeader($shopChatId, $patch);
            $this->auditRecorder->recordCorrelation(
                'shop_inquiries', $shopChatId, 'inquiries', $crmInquiryId, $patch, 'crm_to_shop'
            );
            $this->auditRecorder->recordAudit([
                'direction'        => 'crm_to_shop',
                'source_tier'      => 'crm',
                'target_tier'      => 'shop',
                'module_name'      => 'inquiries',
                'source_record_id' => $crmInquiryId,
                'target_record_id' => $shopChatId,
                'http_method'      => 'PATCH',
                'endpoint_url'     => '/internal/sync/inquiries/' . $crmInquiryId,
                'http_status'      => 200,
                'duration_ms'      => max(0, (int) round(microtime(true) * 1000) - $started),
                'diff_summary'     => ['replicated_messages' => $replicated, 'status' => $patch['status'] ?? null],
                'status'           => 'success',
            ]);

            return true;
        } catch (PDOException $e) {
            error_log('[ShopInquiryCrmSyncService] CRM -> Shop inquiry sync failed: ' . $e->getMessage());
            return false;
        } finally {
            SyncExecutionContext::leave('shop_inquiries', $shopChatId);
        }
    }

    /**
     * @param array<string, mixed> $shopChat
     * @return array{0: ?int, 1: ?int}
     */
    private function resolveCrmIdentity(array $shopChat): array
    {
        [$first, $last] = $this->payloadBuilder->resolveNames($shopChat);
        $resolved = (new ShopSalesIdentityBridge($this->schema, $this->identityResolver))->resolveCompanyAndContact(
            isset($shopChat['company_id']) ? (int) $shopChat['company_id'] : null,
            isset($shopChat['contact_id']) ? (int) $shopChat['contact_id'] : null,
            $first,
            $last,
            (string) ($shopChat['customer_email'] ?? ''),
            isset($shopChat['customer_phone']) ? (string) $shopChat['customer_phone'] : null
        );

        return [$resolved['crm_company_id'], $resolved['crm_contact_id']];
    }

    /** @param array<string, mixed> $shopChat */
    private function resolveExistingCrmId(array $shopChat, int $shopChatId): ?int
    {
        if (isset($shopChat['crm_inquiry_id']) && (int) $shopChat['crm_inquiry_id'] > 0) {
            return (int) $shopChat['crm_inquiry_id'];
        }
        $mapped = $this->auditRecorder->resolveMappedTargetId(
            'shop', 'shop_inquiries', $shopChatId, 'crm', 'inquiries'
        );

        return $mapped ?? $this->repository->findCrmInquiryIdByShopId($shopChatId);
    }

    /** @param array<string, mixed>|null $crmInquiry */
    private function resolveTargetShopChatId(int $crmInquiryId, ?array $crmInquiry): ?int
    {
        if ($crmInquiry !== null && isset($crmInquiry['shop_inquiry_id']) && (int) $crmInquiry['shop_inquiry_id'] > 0) {
            return (int) $crmInquiry['shop_inquiry_id'];
        }
        $mapped = $this->auditRecorder->resolveMappedTargetId(
            'crm', 'inquiries', $crmInquiryId, 'shop', 'shop_inquiries'
        );

        return $mapped ?? $this->repository->findShopChatIdByCrmId($crmInquiryId);
    }
}
