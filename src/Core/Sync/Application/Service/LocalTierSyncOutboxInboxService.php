<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Sync\Infrastructure\Repository\SqlCoreSyncInboxRepository;
use App\Core\Sync\Infrastructure\Repository\SqlCoreSyncOutboxRepository;
use App\Core\Sync\Infrastructure\Repository\SqlNewsletterSystemSyncRepository;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * Application Service coordinating tier-local Outbox claiming, idempotent Inbox application,
 * and Outbox acknowledgement for `SystemSyncOutboxInboxApiController`.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class LocalTierSyncOutboxInboxService
{
    public function __construct(
        private PDO $pdo,
        private ?UniversalCrudServiceInterface $crudService = null,
    ) {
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
     * @return array{event_uuid: string, status: string, local_record_id: ?int}
     */
    public function applyInboxEvent(AppTier $tier, string $uuid, string $moduleName, array $body): array
    {
        $inbox = new SqlCoreSyncInboxRepository($this->pdo, $tier);
        $operation = strtolower(trim((string) ($body['operation'] ?? 'upsert')));
        $payload = is_array($body['payload'] ?? null) ? $body['payload'] : [];
        $sourceTierId = max(1, (int) ($body['source_tier_id'] ?? 1));
        $sourceRecordId = max(0, (int) ($body['source_record_id'] ?? 0));
        $targetRecordId = isset($body['target_record_id']) && (int) $body['target_record_id'] > 0
            ? (int) $body['target_record_id']
            : null;
        $payloadHash = hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_SLASHES));

        $startedTx = $this->beginTransactionIfNeeded();

        try {
            $reserved = $inbox->reserveEvent([
                'event_uuid'       => $uuid,
                'source_tier_id'   => $sourceTierId,
                'module_name'      => $moduleName,
                'source_record_id' => $sourceRecordId,
                'local_record_id'  => $targetRecordId,
                'operation'        => $operation,
                'payload_hash'     => $payloadHash,
            ]);
            if (!$reserved) {
                $this->rollbackIfStarted($startedTx);

                return $this->buildDuplicateResponse($inbox, $uuid);
            }

            $localId = $this->executeLocalMutationInContext(
                $tier,
                $moduleName,
                $operation,
                $targetRecordId,
                $sourceRecordId,
                $payload
            );
            $inbox->markApplied($uuid, $localId);
            $this->commitIfStarted($startedTx);

            return [
                'event_uuid'      => $uuid,
                'status'          => 'applied',
                'local_record_id' => $localId,
            ];
        } catch (Exception $e) {
            $this->rollbackIfStarted($startedTx);

            throw $e;
        }
    }

    /**
     * @param list<string>          $ackedUuids
     * @param array<string, string> $failedErrorsByUuid
     */
    public function acknowledgeOutbox(AppTier $tier, array $ackedUuids, array $failedErrorsByUuid = []): int
    {
        return (new SqlCoreSyncOutboxRepository($this->pdo, $tier))->acknowledge($ackedUuids, $failedErrorsByUuid);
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
    private function buildDuplicateResponse(SqlCoreSyncInboxRepository $inbox, string $uuid): array
    {
        $existing = $inbox->findByEventUuid($uuid);

        return [
            'event_uuid'      => $uuid,
            'status'          => 'duplicate',
            'local_record_id' => isset($existing['local_record_id'])
                ? (int) $existing['local_record_id']
                : null,
        ];
    }

    /** @param array<string, mixed> $payload */
    private function executeLocalMutationInContext(
        AppTier $tier,
        string $moduleName,
        string $operation,
        ?int $targetRecordId,
        int $sourceRecordId,
        array $payload,
    ): ?int {
        SyncExecutionContext::enter($moduleName, $targetRecordId ?? $sourceRecordId);
        try {
            return $this->mutateLocalRecord($tier, $moduleName, $operation, $targetRecordId, $payload);
        } finally {
            SyncExecutionContext::leave($moduleName, $targetRecordId ?? $sourceRecordId);
        }
    }

    /** @param array<string, mixed> $payload */
    private function mutateLocalRecord(
        AppTier $tier,
        string $moduleName,
        string $operation,
        ?int $targetRecordId,
        array $payload,
    ): ?int {
        if (
            in_array($moduleName, ['shop_newsletter', 'newsletter'], true)
            && ($tier->isStorefront() || $this->crudService === null)
        ) {
            return $this->mutateLocalNewsletterRecord($tier, $operation, $targetRecordId, $payload);
        }
        if ($this->crudService === null) {
            return $targetRecordId;
        }

        $sysCtx = PermissionContext::createSuperuser(actorTierId: $tier->tierId());
        if ($operation === 'delete') {
            if ($targetRecordId !== null) {
                $this->crudService->updateRecordStatus($moduleName, $targetRecordId, 3, $sysCtx, $tier->value);
            }
            $resultId = $targetRecordId;
        } elseif ($targetRecordId !== null && $operation !== 'create') {
            $this->crudService->update($moduleName, $targetRecordId, ['_level' => $tier->value] + $payload, $sysCtx);
            $resultId = $targetRecordId;
        } else {
            $resultId = $this->crudService->create($moduleName, ['_level' => $tier->value] + $payload, $sysCtx);
        }

        return $resultId;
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

        return $id > 0 ? $id : $targetRecordId;
    }
}
