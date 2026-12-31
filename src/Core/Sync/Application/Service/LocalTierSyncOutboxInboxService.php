<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Sync\Application\DTO\SyncHubPayloadDto;
use App\Core\Sync\Infrastructure\Repository\{
    SqlCoreSyncInboxRepository, SqlCoreSyncOutboxRepository, SqlSyncAuditRepository
};
use App\Core\Sync\Vault\Application\Service\PostSyncEvictionService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Commerce\Catalog\Infrastructure\Repository\SqlTierCatalogRepository;
use App\Core\Content\Settings\Infrastructure\Cache\CmsGlobalsDiskCache;
use DomainException;
use Exception;
use PDO;
use PDOException;

/**
 * Application Service coordinating tier-local Outbox claiming, idempotent Inbox application,
 * and Outbox acknowledgement for `SystemSyncOutboxInboxApiController`.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class LocalTierSyncOutboxInboxService
{
    /** @var list<string> Security/identity columns stripped from generic cross-tier sync payloads. */
    private const array STRIPPED_PRIVILEGE_COLUMNS = [
        'access_id', 'api_key_hash', 'auth_mode', 'is_ai_agent', 'is_superuser', 'is_system_account',
        'mfa_secret', 'password_hash', 'profile_id', 'secret_hash', 'totp_secret',
    ];

    /** @var list<string> Public storefront modules triggering globals/category cache invalidation. */
    private const array CMS_CACHE_MODULES = [
        'menu', 'cms_menu', 'layout_widgets', 'view_templates', 'pages', 'cms_pages',
        'categories', 'cms_categories', 'products', 'cms_products', 'services', 'cms_services',
    ];

    private LocalTierInboxSpecialEventApplier $specialApplier;

    public function __construct(
        private PDO $pdo,
        private ?UniversalCrudServiceInterface $crudService = null,
        ?LocalTierInboxSpecialEventApplier $specialApplier = null,
    ) {
        $this->specialApplier = $specialApplier ?? new LocalTierInboxSpecialEventApplier($this->pdo);
    }

    /** @return list<array<string, mixed>> */
    public function claimOutboxBatch(AppTier $tier, int $limit = 50): array
    {
        return (new SqlCoreSyncOutboxRepository($this->pdo, $tier))->claimPendingBatch($limit);
    }

    /**
     * Atomically reserves the inbox `event_uuid` inside a transaction before mutating local data.
     *
     * @param array<string, mixed> $body
     * @return array{event_uuid: string, status: string, local_record_id: ?int, correlated_ids?: array<string, ?int>}
     */
    public function applyInboxEvent(AppTier $tier, string $uuid, string $moduleName, array $body): array
    {
        $normalizedModule = strtolower(trim($moduleName));
        $this->assertSyncableTargetModule($tier, $normalizedModule);
        $inbox = new SqlCoreSyncInboxRepository($this->pdo, $tier);
        $operation = strtolower(trim((string) ($body['operation'] ?? 'upsert')));
        $rawPayload = is_array($body['payload'] ?? null) ? $body['payload'] : [];
        $payload = $this->sanitizeSyncPayload($rawPayload);
        $sourceTierId = max(1, (int) ($body['source_tier_id'] ?? 1));
        $sourceRecordId = max(0, (int) ($body['source_record_id'] ?? 0));
        $targetRecordId = isset($body['target_record_id']) && (int) $body['target_record_id'] > 0
            ? (int) $body['target_record_id'] : null;
        $payloadHash = hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_SLASHES));
        $startedTx = $this->beginTransactionIfNeeded();

        try {
            $reserved = $inbox->reserveEvent([
                'event_uuid' => $uuid, 'source_tier_id' => $sourceTierId, 'module_name' => $normalizedModule,
                'source_record_id' => $sourceRecordId, 'local_record_id' => $targetRecordId,
                'operation' => $operation, 'payload_hash' => $payloadHash,
            ]);
            if (!$reserved) {
                $this->rollbackIfStarted($startedTx);

                return $this->buildDuplicateResponse($inbox, $uuid, $payloadHash);
            }

            $correlated = null;
            if (in_array($normalizedModule, ['cms_forms', 'forms'], true) && $tier->hasCapability('workspace')) {
                $correlated = $this->executeShopFormMutationInContext(
                    $uuid, $targetRecordId, $sourceRecordId, $payload
                );
                $localId = (int) ($correlated['form_submission_id'] ?? 0);
            } else {
                $localId = $this->executeLocalMutationInContext($tier, $normalizedModule, [
                    'operation' => $operation, 'target_record_id' => $targetRecordId,
                    'source_record_id' => $sourceRecordId, 'source_tier_id' => $sourceTierId,
                    'conflict_resolution' => (string) ($body['conflict_resolution'] ?? 'workspace_wins'),
                    'payload' => $payload,
                ]);
            }
            $inbox->markApplied($uuid, $localId);
            $this->commitIfStarted($startedTx);
            $srcSlug = AppTier::tryFromTierId($sourceTierId)->value ?? AppTier::controlPlane()->value;
            SqlSyncAuditRepository::recordLocalTierEvent($this->pdo, $tier, [
                'trace_id' => $uuid, 'direction' => "{$srcSlug}_to_{$tier->value}", 'source_tier' => $srcSlug,
                'target_tier' => $tier->value, 'module_name' => $normalizedModule,
                'source_record_id' => $sourceRecordId, 'target_record_id' => $localId, 'http_method' => 'POST',
                'status' => 'success', 'endpoint_url' => "/api/v1/{$tier->folderName()}/system/sync/inbox",
                'http_status' => 200,
            ]);
            if ($tier->hasCapability('cms') && in_array($normalizedModule, self::CMS_CACHE_MODULES, true)) {
                CmsGlobalsDiskCache::invalidateAll();
                SqlTierCatalogRepository::resetCategorySnapshotCache();
            }

            $response = ['event_uuid' => $uuid, 'status' => 'applied', 'local_record_id' => $localId];
            if ($correlated !== null) {
                $response['correlated_ids'] = $correlated;
            }

            return $response;
        } catch (Exception $e) {
            $this->rollbackIfStarted($startedTx);

            throw $e;
        }
    }

    /**
     * Applies a validated batch of inbox events in one HTTP round-trip with per-item SAVEPOINT failure isolation.
     *
     * @param list<SyncHubPayloadDto> $events
     * @return list<array<string, mixed>>
     */
    public function applyInboxBatch(AppTier $tier, array $events): array
    {
        $useBatchSavepoints = count($events) > 1 && !$this->pdo->inTransaction();
        if ($useBatchSavepoints) {
            $this->pdo->beginTransaction();
        }
        $this->specialApplier->beginBatchScope();

        $inboxRepo = new SqlCoreSyncInboxRepository($this->pdo, $tier);
        try {
            $results = [];
            foreach ($events as $idx => $dto) {
                $results[] = $this->applySingleBatchItem($tier, $inboxRepo, $dto, $idx, $useBatchSavepoints);
            }
            $this->commitIfStarted($useBatchSavepoints);

            return $results;
        } catch (Exception $e) {
            $this->rollbackIfStarted($useBatchSavepoints);

            throw $e;
        } finally {
            $this->specialApplier->endBatchScope();
        }
    }

    /** @return array<string, mixed> */
    private function applySingleBatchItem(
        AppTier $tier,
        SqlCoreSyncInboxRepository $inboxRepo,
        SyncHubPayloadDto $dto,
        int $index,
        bool $useSavepoint,
    ): array {
        $uuid = trim($dto->eventUuid);
        if ($useSavepoint) {
            $inboxRepo->createBatchSavepoint($index);
        }

        try {
            $applied = $this->applyInboxEvent($tier, $uuid, trim($dto->moduleName), $dto->toInboxArray());
            if ($useSavepoint) {
                $inboxRepo->releaseBatchSavepoint($index);
            }

            return $applied;
        } catch (Exception $e) {
            if ($useSavepoint && $this->pdo->inTransaction()) {
                $inboxRepo->rollbackToBatchSavepoint($index);
            }

            return [
                'event_uuid' => $uuid, 'status' => 'failed', 'local_record_id' => null, 'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * @param list<string>          $ackedUuids
     * @param array<string, string> $failedErrorsByUuid
     */
    public function acknowledgeOutbox(AppTier $tier, array $ackedUuids, array $failedErrorsByUuid = []): int
    {
        $updated = (new SqlCoreSyncOutboxRepository($this->pdo, $tier))->acknowledge($ackedUuids, $failedErrorsByUuid);
        if ($ackedUuids !== []) {
            (new PostSyncEvictionService($this->pdo))->evictAfterOutboxAck($tier, $ackedUuids);
        }

        return $updated;
    }

    private function beginTransactionIfNeeded(): bool
    {
        if ($this->pdo->inTransaction()) {
            return false;
        }
        $this->pdo->beginTransaction();

        return true;
    }

    private function commitIfStarted(bool $startedTx): void
    {
        if ($startedTx && $this->pdo->inTransaction()) {
            $this->pdo->commit();
        }
    }

    private function rollbackIfStarted(bool $startedTx): void
    {
        if ($startedTx && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    /** @return array{event_uuid: string, status: string, local_record_id: ?int} */
    private function buildDuplicateResponse(
        SqlCoreSyncInboxRepository $inbox, string $uuid, string $payloadHash
    ): array {
        $existing = $inbox->findByEventUuid($uuid);
        $storedHash = is_array($existing) ? (string) ($existing['payload_hash'] ?? '') : '';
        if ($storedHash !== '' && !hash_equals($storedHash, $payloadHash)) {
            error_log(sprintf('[LocalTierSyncOutboxInboxService] Payload hash mismatch for reused UUID %s.', $uuid));
            throw new DomainException('Idempotency conflict: event UUID already exists with a different payload.', 409);
        }

        return [
            'event_uuid'      => $uuid,
            'status'          => 'duplicate',
            'local_record_id' => isset($existing['local_record_id']) ? (int) $existing['local_record_id'] : null,
        ];
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function executeShopFormMutationInContext(
        string $eventUuid, ?int $targetRecordId, int $sourceRecordId, array $payload
    ): array {
        SyncExecutionContext::enter('forms', $targetRecordId ?? $sourceRecordId);
        try {
            return (new FormSubmissionSyncTargetHandler($this->pdo))
                ->applyFormSubmissionPayload($payload, $eventUuid, $targetRecordId);
        } finally {
            SyncExecutionContext::leave('forms', $targetRecordId ?? $sourceRecordId);
        }
    }

    /** @param array<string, mixed> $cmd */
    private function executeLocalMutationInContext(AppTier $tier, string $moduleName, array $cmd): ?int
    {
        $lockId = $cmd['target_record_id'] ?? $cmd['source_record_id'];
        SyncExecutionContext::enter($moduleName, $lockId);
        try {
            $special = $this->specialApplier->tryApplySpecialMutation(
                $tier, $moduleName, $cmd['operation'], $cmd['target_record_id'],
                $cmd['payload'], $this->crudService !== null
            );

            return $special['handled']
                ? $special['local_id']
                : $this->mutateCrudServiceRecord($tier, $moduleName, $cmd);
        } finally {
            SyncExecutionContext::leave($moduleName, $lockId);
        }
    }

    /**
     * @param array{
     *     operation: string, target_record_id: ?int, source_tier_id: int,
     *     conflict_resolution: string, payload: array<string, mixed>
     * } $cmd
     */
    private function mutateCrudServiceRecord(AppTier $tier, string $moduleName, array $cmd): ?int
    {
        $targetRecordId = $cmd['target_record_id'];
        if ($this->crudService === null) {
            return $targetRecordId;
        }
        $operation = $cmd['operation'];
        $payload = $cmd['payload'];
        $sysCtx = PermissionContext::createSuperuser(actorTierId: $tier->tierId());
        $cleanPayload = $this->stripInternalHydrationKeys($payload);
        $tierPayload = ['_level' => $tier->value] + $cleanPayload;
        $resultId = $targetRecordId;

        if ($operation === 'delete') {
            if (
                $targetRecordId !== null
                && $this->specialApplier->recordExistsInCrudTable($tier, $moduleName, $targetRecordId)
            ) {
                $this->crudService->updateRecordStatus($moduleName, $targetRecordId, 3, $sysCtx, $tier->value);
            }
        } elseif (
            $targetRecordId !== null
            && $operation !== 'create'
            && $this->specialApplier->recordExistsInCrudTable($tier, $moduleName, $targetRecordId)
        ) {
            $this->crudService->update($moduleName, $targetRecordId, $tierPayload, $sysCtx);
        } else {
            $resultId = (new SyncDuplicateConflictResolverService($this->pdo))->createOrLinkViaCrud(
                $this->crudService, $tier, $moduleName, $cleanPayload,
                $sysCtx, $cmd['source_tier_id'], $cmd['conflict_resolution']
            );
        }
        $this->specialApplier->bindHydratedRecordToLeaseIfRequested($tier, $moduleName, $resultId, $payload);

        return $resultId;
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function stripInternalHydrationKeys(array $payload): array
    {
        unset($payload['_hydration_lease_uuid'], $payload['_ephemeral_expires_at']);

        return $payload;
    }

    private function assertSyncableTargetModule(AppTier $tier, string $moduleName): void
    {
        if (
            $moduleName === ''
            || preg_match(SyncHubPayloadDto::MODULE_PATTERN, $moduleName) !== 1
            || in_array($moduleName, SyncHubPayloadDto::FORBIDDEN_IDENTITY_AND_SECURITY_MODULES, true)
        ) {
            throw new DomainException(
                sprintf('Module [%s] is forbidden for generic cross-tier inbox synchronization.', $moduleName)
            );
        }
        if (LocalTierInboxSpecialEventApplier::isSpecialSyncableModule($tier, $moduleName)) {
            return;
        }

        try {
            $row = (new SqlCoreSyncInboxRepository($this->pdo, $tier))->fetchModuleSyncCatalogRow($tier, $moduleName);
        } catch (PDOException $e) {
            error_log('[LocalTierSyncOutboxInboxService] module catalog probe failed: ' . $e->getMessage());
            throw new DomainException(
                sprintf('Unable to verify target module [%s] against tier catalog.', $moduleName), 503, $e
            );
        }

        if (
            !is_array($row)
            || (array_key_exists('is_active', $row) && empty($row['is_active']))
            || ((int) ($row['special_access'] ?? 0)) !== 1
            || !empty($row['is_configuration'])
        ) {
            throw new DomainException(sprintf(
                'Module [%s] is not an active syncable business module on tier [%s].',
                $moduleName,
                $tier->value
            ));
        }
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function sanitizeSyncPayload(array $payload): array
    {
        foreach (self::STRIPPED_PRIVILEGE_COLUMNS as $forbiddenCol) {
            unset($payload[$forbiddenCol]);
        }

        return $payload;
    }
}
