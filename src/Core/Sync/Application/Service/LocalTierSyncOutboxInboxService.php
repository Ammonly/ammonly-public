<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Sync\Application\DTO\SyncHubPayloadDto;
use App\Core\Sync\Infrastructure\Repository\SqlCoreSyncInboxRepository;
use App\Core\Sync\Infrastructure\Repository\SqlCoreSyncOutboxRepository;
use App\Core\Sync\Infrastructure\Repository\SqlNewsletterSystemSyncRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\User\Invoices\Infrastructure\Ksef\Logging\KsefSyncProgressLogger;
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
        'access_id',
        'api_key_hash',
        'auth_mode',
        'is_ai_agent',
        'is_superuser',
        'is_system_account',
        'mfa_secret',
        'password_hash',
        'profile_id',
        'secret_hash',
        'totp_secret',
    ];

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
        $normalizedModule = strtolower(trim($moduleName));
        $this->assertSyncableTargetModule($tier, $normalizedModule);
        $inbox = new SqlCoreSyncInboxRepository($this->pdo, $tier);
        $operation = strtolower(trim((string) ($body['operation'] ?? 'upsert')));
        $rawPayload = is_array($body['payload'] ?? null) ? $body['payload'] : [];
        $payload = $this->sanitizeSyncPayload($rawPayload);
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
                'module_name'      => $normalizedModule,
                'source_record_id' => $sourceRecordId,
                'local_record_id'  => $targetRecordId,
                'operation'        => $operation,
                'payload_hash'     => $payloadHash,
            ]);
            if (!$reserved) {
                $this->rollbackIfStarted($startedTx);

                return $this->buildDuplicateResponse($inbox, $uuid, $payloadHash);
            }

            $localId = $this->executeLocalMutationInContext(
                $tier,
                $normalizedModule,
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
    private function buildDuplicateResponse(
        SqlCoreSyncInboxRepository $inbox,
        string $uuid,
        string $payloadHash,
    ): array {
        $existing = $inbox->findByEventUuid($uuid);
        $storedHash = is_array($existing) ? (string) ($existing['payload_hash'] ?? '') : '';
        if ($storedHash !== '' && !hash_equals($storedHash, $payloadHash)) {
            error_log(sprintf(
                '[LocalTierSyncOutboxInboxService] Payload hash mismatch for reused event UUID %s.',
                $uuid
            ));
            throw new DomainException('Idempotency conflict: event UUID already exists with a different payload.', 409);
        }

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
        if (in_array($moduleName, ['logs_ksef', 'ksef_sync_logs'], true) && $tier->isControlPlane()) {
            $ingestedId = KsefSyncProgressLogger::ingestOutboxLogToPanel($this->pdo, $payload);

            return $ingestedId > 0 ? $ingestedId : $targetRecordId;
        }
        if (
            in_array($moduleName, ['shop_newsletter', 'newsletter'], true)
            && ($tier->isStorefront() || $this->crudService === null)
        ) {
            return $this->mutateLocalNewsletterRecord($tier, $operation, $targetRecordId, $payload);
        }

        return $this->mutateCrudServiceRecord($tier, $moduleName, $operation, $targetRecordId, $payload);
    }

    /** @param array<string, mixed> $payload */
    private function mutateCrudServiceRecord(
        AppTier $tier,
        string $moduleName,
        string $operation,
        ?int $targetRecordId,
        array $payload,
    ): ?int {
        if ($this->crudService === null) {
            return $targetRecordId;
        }
        $sysCtx = PermissionContext::createSuperuser(actorTierId: $tier->tierId());
        $tierPayload = ['_level' => $tier->value] + $payload;
        $resultId = $targetRecordId;
        if ($operation === 'delete') {
            if ($targetRecordId !== null) {
                $this->crudService->updateRecordStatus($moduleName, $targetRecordId, 3, $sysCtx, $tier->value);
            }
        } elseif ($targetRecordId !== null && $operation !== 'create') {
            $this->crudService->update($moduleName, $targetRecordId, $tierPayload, $sysCtx);
        } else {
            $resultId = $this->crudService->create($moduleName, $tierPayload, $sysCtx);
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

    private function assertSyncableTargetModule(AppTier $tier, string $moduleName): void
    {
        if (
            $moduleName === ''
            || preg_match(SyncHubPayloadDto::MODULE_PATTERN, $moduleName) !== 1
            || in_array($moduleName, SyncHubPayloadDto::FORBIDDEN_IDENTITY_AND_SECURITY_MODULES, true)
        ) {
            throw new DomainException(sprintf(
                'Module [%s] is forbidden for generic cross-tier inbox synchronization.',
                $moduleName
            ));
        }
        if (in_array($moduleName, ['newsletter', 'shop_newsletter'], true)) {
            return;
        }
        if ($moduleName === 'logs_ksef' && $tier->isControlPlane()) {
            return;
        }

        $modulesTable = SqlIdentifierValidator::quote($tier->coreTable('module_records'));
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `is_active`, `is_configuration`, `special_access`
                 FROM {$modulesTable}
                 WHERE `name` = :name
                 LIMIT 1"
            );
            $stmt->execute([':name' => $moduleName]);
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
        } catch (PDOException $e) {
            error_log('[LocalTierSyncOutboxInboxService] module catalog probe failed: ' . $e->getMessage());

            throw new DomainException(
                sprintf('Unable to verify target module [%s] against tier catalog.', $moduleName),
                503,
                $e
            );
        }

        if (
            !is_array($row)
            || empty($row['is_active'])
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

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function sanitizeSyncPayload(array $payload): array
    {
        foreach (self::STRIPPED_PRIVILEGE_COLUMNS as $forbiddenCol) {
            unset($payload[$forbiddenCol]);
        }

        return $payload;
    }
}
