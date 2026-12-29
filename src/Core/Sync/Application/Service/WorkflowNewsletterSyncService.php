<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\ClusterAwareTierApiClient;
use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Security\Cryptography\TierCryptographicSigner;
use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Domain\Repository\WorkflowNewsletterSyncRepositoryInterface;
use App\Core\Sync\Infrastructure\Client\ClusterSyncPeerClientFactory;
use App\Core\Sync\Infrastructure\Repository\HttpWorkflowNewsletterSyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlNewsletterSystemSyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlSyncAuditRepository;
use App\Core\Sync\Infrastructure\Repository\SqlSyncIdentityMapRepository;
use App\Core\Sync\Infrastructure\Repository\SqlWorkflowNewsletterSyncRepository;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Application\Service\TierTopologyService;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;
use PDOException;

/**
 * Panel Control Plane orchestrator for bidirectional `event_uuid` Newsletter event synchronization
 * (`Shop` `s_mod_newsletter_records` <-> `Panel` <-> `CRM` `c_mod_newsletter_records`, never replicating `error`).
 */
final readonly class WorkflowNewsletterSyncService
{
    private const int SHOP_SYNC_PROFILE_ID = 2;

    public function __construct(
        private WorkflowNewsletterSyncRepositoryInterface $repository,
        private ?SyncIdentityMapRepositoryInterface $identityMap = null,
        private ?SyncAuditRepositoryInterface $auditRepository = null,
        private ?PDO $panelPdo = null,
    ) {
    }

    public static function createFromPdo(
        PDO $pdo,
        ?TierApiClientInterface $systemApiClient = null,
        ?string $basePath = null,
    ): self {
        $root = $basePath ?? dirname(__DIR__, 5);
        $peerStore = new ClusterPeerKeyStore($root);
        $peerFactory = new ClusterSyncPeerClientFactory($peerStore);
        $signedClient = $systemApiClient ?? new ClusterAwareTierApiClient(
            AppTier::panel(),
            null,
            new TierTopologyService($pdo),
            $peerStore,
            new TierCryptographicSigner(),
            $root
        );
        [$crmUrl] = $peerFactory->resolveEndpointAndToken(AppTier::workspace());
        [$shopUrl] = $peerFactory->resolveEndpointAndToken(AppTier::cms());
        $repo = new HttpWorkflowNewsletterSyncRepository(
            SqlWorkflowNewsletterSyncRepository::fromPanelEnvironment($pdo),
            $crmUrl !== '' ? $signedClient : null,
            $shopUrl !== '' ? $signedClient : null,
            new SqlNewsletterSystemSyncRepository($pdo)
        );

        return new self(
            $repo,
            new SqlSyncIdentityMapRepository($pdo),
            new SqlSyncAuditRepository($pdo),
            $pdo
        );
    }

    public function consumeLastSyncError(): ?string
    {
        return $this->repository instanceof HttpWorkflowNewsletterSyncRepository
            ? $this->repository->consumeLastError()
            : null;
    }

    public function syncDictionaryToShop(): int
    {
        try {
            return $this->repository->replicateCategoryPicklistToShop();
        } catch (Exception $e) {
            error_log('[WorkflowNewsletterSyncService] Dictionary sync skipped: ' . $e->getMessage());

            return 0;
        }
    }

    public function syncShopSubscriptionToCrm(int $shopEventId): ?int
    {
        if (
            $shopEventId <= 0
            || SyncExecutionContext::isSuppressed('cms_newsletter', $shopEventId)
            || !$this->repository->canAccessTier('workspace')
        ) {
            return null;
        }

        $shopRow = $this->repository->findShopEventById($shopEventId);

        return $shopRow !== null ? $this->persistShopEventToCrm($shopEventId, $shopRow) : null;
    }

    public function syncCrmRecordToShop(int $crmRecordId, ?string $operation = null): bool
    {
        $shopOnDemand = $this->panelPdo instanceof PDO
            && (new TierResidencyPolicy($this->panelPdo))->isOnDemandTier(AppTier::cms(), $this->panelPdo);
        if (
            $crmRecordId <= 0
            || SyncExecutionContext::isSuppressed('newsletter', $crmRecordId)
            || !$this->repository->canAccessTier('cms')
            || $shopOnDemand
        ) {
            return false;
        }

        return $this->persistCrmEventToShop($crmRecordId, $operation ?? 'create');
    }

    /** @return array{dictionary_values: int, shop_to_crm: int, crm_to_shop: int} */
    public function reconcileNewsletterBatch(int $limit = 100): array
    {
        $dictionaryValues = $this->syncDictionaryToShop();
        $shopToCrm = 0;
        foreach ($this->repository->findShopSubscriptionIdsForReconciliation($limit) as $shopEventId) {
            if ($this->syncShopSubscriptionToCrm($shopEventId) !== null) {
                $shopToCrm++;
            }
        }

        $crmToShop = 0;
        $shopOnDemand = $this->panelPdo instanceof PDO
            && (new TierResidencyPolicy($this->panelPdo))->isOnDemandTier(AppTier::cms(), $this->panelPdo);
        if (!$shopOnDemand) {
            foreach ($this->repository->findCrmNewsletterIdsForReconciliation($limit) as $crmId) {
                if ($this->syncCrmRecordToShop($crmId, 'create')) {
                    $crmToShop++;
                }
            }
        }

        return [
            'dictionary_values' => $dictionaryValues, 'shop_to_crm' => $shopToCrm, 'crm_to_shop' => $crmToShop,
        ];
    }

    /** @param array<string, mixed> $shopRow */
    private function persistShopEventToCrm(int $shopEventId, array $shopRow): ?int
    {
        $uuid = trim((string) ($shopRow['event_uuid'] ?? ''));
        $email = strtolower(trim((string) ($shopRow['email'] ?? '')));
        $status = strtolower(trim((string) ($shopRow['newsletter_status'] ?? 'subscribed')));
        if ($uuid === '' || $email === '' || $status === 'error') {
            return null;
        }

        $started = (int) round(microtime(true) * 1000);
        SyncExecutionContext::enter('cms_newsletter', $shopEventId);

        $resultId = null;
        try {
            $existingCrm = $this->repository->findCrmEventByUuid($uuid);
            if ($existingCrm !== null) {
                $resultId = (int) $existingCrm['id'];
                $this->finalizeSyncTrace($shopEventId, $resultId, 'shop_to_crm', 'PUT', $started, [
                    'event_uuid' => $uuid, 'email' => $email, 'status' => $existingCrm['newsletter_status'] ?? $status,
                ]);
            } else {
                $crmPayload = $this->buildCrmEventPayloadFromShop($shopRow, $uuid, $email, $status);
                $crmId = $this->repository->upsertCrmEvent($crmPayload, null);
                if ($crmId > 0) {
                    $resultId = $crmId;
                    $this->finalizeSyncTrace($shopEventId, $crmId, 'shop_to_crm', 'POST', $started, [
                        'event_uuid' => $uuid, 'email' => $email, 'status' => $status,
                    ]);
                }
            }
        } catch (Exception $e) {
            error_log('[WorkflowNewsletterSyncService] Shop -> CRM event sync failed: ' . $e->getMessage());
            $this->repository->enqueueRetryJob(
                'cms', 'workspace', 'cms_newsletter', $shopEventId, 'create', $e->getMessage()
            );
        } finally {
            SyncExecutionContext::leave('cms_newsletter', $shopEventId);
        }

        return $resultId;
    }

    private function persistCrmEventToShop(int $crmRecordId, string $operation): bool
    {
        $started = (int) round(microtime(true) * 1000);
        SyncExecutionContext::enter('newsletter', $crmRecordId);

        $result = false;
        try {
            $crmRow = $this->repository->findCrmEventById($crmRecordId);
            $isRevoked = $operation === 'delete' || $crmRow === null || (int) ($crmRow['special_access'] ?? 1) !== 1;
            if ($isRevoked) {
                $result = $this->propagateRevocationToShop($crmRecordId, $crmRow, $started);
            } else {
                $status = strtolower(trim((string) ($crmRow['newsletter_status'] ?? '')));
                $uuid = trim((string) ($crmRow['event_uuid'] ?? ''));
                $email = strtolower(trim((string) ($crmRow['email'] ?? '')));
                $campaignName = trim((string) ($crmRow['campaign_public_name'] ?? ''));
                if ($status !== 'error' && $uuid !== '' && $email !== '' && $campaignName !== '') {
                    $result = $this->upsertShopFromCrmRow(
                        $crmRow, $crmRecordId, $uuid, $email, $campaignName, $status, $started
                    );
                }
            }
        } catch (Exception $e) {
            error_log('[WorkflowNewsletterSyncService] CRM -> Shop event sync failed: ' . $e->getMessage());
            $this->repository->enqueueRetryJob(
                'workspace', 'cms', 'newsletter', $crmRecordId, $operation, $e->getMessage()
            );
        } finally {
            SyncExecutionContext::leave('newsletter', $crmRecordId);
        }

        return $result;
    }

    /** @param array<string, mixed> $crmRow */
    private function upsertShopFromCrmRow(
        array $crmRow,
        int $crmRecordId,
        string $uuid,
        string $email,
        string $campaignName,
        string $status,
        int $started,
    ): bool {
        if ($this->repository->findShopEventByUuid($uuid) !== null) {
            return true;
        }
        $shopPayload = [
            'event_uuid' => $uuid, 'campaign_public_name' => $campaignName, 'email' => $email,
            'first_name' => (string) ($crmRow['first_name'] ?? ''), 'last_name' => $crmRow['last_name'] ?? null,
            'newsletter_status' => $status,
            'requested_action' => (string) (($crmRow['requested_action'] ?? '') ?: match ($status) {
                'confirmed' => 'confirm', 'unsubscribed' => 'unsubscribe', default => 'subscribe',
            }),
            'occurred_at' => (string) (($crmRow['occurred_at'] ?? '') ?: gmdate('Y-m-d H:i:s.u')),
            'ip_address' => $crmRow['ip_address'] ?? null, 'user_agent' => $crmRow['user_agent'] ?? null,
            'source' => (string) (($crmRow['source'] ?? '') ?: 'crm_manual'),
            'language_code' => (string) (($crmRow['language_code'] ?? '') ?: 'en'),
            'consent_version' => $crmRow['consent_version'] ?? null, 'special_access' => 1,
        ];
        $shopId = $this->repository->upsertShopEvent($shopPayload, null);
        if ($shopId > 0) {
            $this->finalizeSyncTrace($shopId, $crmRecordId, 'crm_to_shop', 'POST', $started, [
                'event_uuid' => $uuid, 'email' => $email, 'status' => $status,
            ]);
        }

        return $shopId > 0;
    }

    /** @param array<string, mixed>|null $crmRow */
    private function propagateRevocationToShop(int $crmRecordId, ?array $crmRow, int $started): bool
    {
        $uuid = trim((string) ($crmRow['event_uuid'] ?? ''));
        $shopRow = $uuid !== '' ? $this->repository->findShopEventByUuid($uuid) : null;
        if ($shopRow === null) {
            $mappedId = $this->identityMap?->resolveTargetId(
                'workspace',
                'newsletter',
                $crmRecordId,
                'cms',
                'cms_newsletter'
            );
            $shopRow = ($mappedId !== null && $mappedId > 0) ? $this->repository->findShopEventById($mappedId) : null;
        }
        if ($shopRow === null) {
            return false;
        }

        $shopId = (int) $shopRow['id'];
        $access = $crmRow !== null ? (int) ($crmRow['special_access'] ?? 3) : 3;
        SyncExecutionContext::enter('cms_newsletter', $shopId);
        try {
            $updatedId = $this->repository->upsertShopEvent(['special_access' => $access === 1 ? 3 : $access], $shopId);
        } finally {
            SyncExecutionContext::leave('cms_newsletter', $shopId);
        }
        if ($updatedId > 0) {
            $this->finalizeSyncTrace($shopId, $crmRecordId, 'crm_to_shop', 'PUT', $started, [
                'event_uuid' => $shopRow['event_uuid'] ?? '', 'special_access' => $access,
            ]);
        }

        return $updatedId > 0;
    }

    /**
     * @param array<string, mixed> $shopRow
     * @return array<string, mixed>
     */
    private function buildCrmEventPayloadFromShop(
        array $shopRow,
        string $uuid,
        string $email,
        string $status,
    ): array {
        $extraJson = $shopRow['contact_payload_json'] ?? null;
        $extra = (is_string($extraJson) && trim($extraJson) !== '') ? json_decode($extraJson, true) : null;
        $firstName = substr(trim((string) ($shopRow['first_name'] ?? '')), 0, 64);
        $lastName = substr(trim((string) ($shopRow['last_name'] ?? '')), 0, 64);
        $contactMap = array_merge(is_array($extra) ? $extra : [], [
            'email'      => $email,
            'first_name' => $firstName,
            'last_name'  => $lastName,
        ]);

        return [
            'event_uuid'               => $uuid,
            'campaign_public_name'     => trim((string) ($shopRow['campaign_public_name'] ?? '')),
            'email'                    => $email,
            'first_name'               => $firstName,
            'last_name'                => $lastName !== '' ? $lastName : null,
            'newsletter_status'        => $status,
            'requested_action'         => (string) (($shopRow['requested_action'] ?? '') ?: match ($status) {
                'confirmed' => 'confirm', 'unsubscribed' => 'unsubscribe', default => 'subscribe',
            }),
            'occurred_at'              => (string) (($shopRow['occurred_at'] ?? '') ?: gmdate('Y-m-d H:i:s.u')),
            'ip_address'               => $shopRow['ip_address'] ?? null,
            'user_agent'               => $shopRow['user_agent'] ?? null,
            'source'                   => (string) (($shopRow['source'] ?? '') ?: 'shop_plugin'),
            'language_code'            => (string) (($shopRow['language_code'] ?? '') ?: 'en'),
            'consent_version'          => $shopRow['consent_version'] ?? null,
            'raw_contact_payload_json' => json_encode(
                $contactMap,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ) ?: '{}',
            'special_access'           => 1,
        ];
    }

    /** @param array<string, mixed> $summary */
    private function finalizeSyncTrace(
        int $shopId,
        int $crmId,
        string $direction,
        string $httpMethod,
        int $started,
        array $summary,
    ): void {
        try {
            if ($this->identityMap !== null) {
                $hash = hash('sha256', (string) json_encode($summary));
                $this->identityMap->recordMapping(new SyncIdentityMapPayloadDto(
                    self::SHOP_SYNC_PROFILE_ID, 'cms', 'cms_newsletter', $shopId,
                    'workspace', 'newsletter', $crmId, $hash, $hash, lastSyncDirection: $direction
                ));
            }
        } catch (PDOException $e) {
            error_log('[WorkflowNewsletterSyncService] Identity map skip: ' . $e->getMessage());
        }

        try {
            $this->auditRepository?->log([
                'profile_id'       => self::SHOP_SYNC_PROFILE_ID,
                'direction'        => $direction,
                'source_tier'      => $direction === 'shop_to_crm' ? 'cms' : 'workspace',
                'target_tier'      => $direction === 'shop_to_crm' ? 'workspace' : 'cms',
                'module_name'      => $direction === 'shop_to_crm' ? 'cms_newsletter' : 'newsletter',
                'source_record_id' => $direction === 'shop_to_crm' ? $shopId : $crmId,
                'target_record_id' => $direction === 'shop_to_crm' ? $crmId : $shopId,
                'http_method'      => $httpMethod,
                'endpoint_url'     => '/internal/sync/newsletter/' . $shopId,
                'http_status'      => $httpMethod === 'POST' ? 201 : 200,
                'duration_ms'      => max(0, (int) round(microtime(true) * 1000) - $started),
                'request_payload'  => $summary,
                'status'           => 'success',
            ]);
        } catch (PDOException $e) {
            error_log('[WorkflowNewsletterSyncService] Audit log skip: ' . $e->getMessage());
        }
    }
}
