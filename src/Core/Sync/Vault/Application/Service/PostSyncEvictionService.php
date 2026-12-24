<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Sync\Application\Service\SyncExecutionContext;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Infrastructure\Repository\SqlOnDemandEvictionRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use PDO;

/**
 * Post-Sync Auto-Purge & Lease Eviction Service for `On-Demand` Tiers (`TierResidencyMode::OnDemand`).
 *
 * Evicts acknowledged local intake/ephemeral rows inside `SyncExecutionContext::runLocalEviction()`
 * (preventing cascading `DELETE` replication and local CRUD audit PII retention) while respecting
 * active reference-counted hydration leases, pending outbox mutations, and unsettled payment webhooks.
 *
 * @package App\Core\Sync\Vault\Application\Service
 */
final readonly class PostSyncEvictionService
{
    private const string TS_MICRO = 'Y-m-d H:i:s.u';
    private const string TS_SEC = 'Y-m-d H:i:s';

    private TierResidencyPolicy $residencyPolicy;
    private SqlOnDemandEvictionRepository $repo;

    public function __construct(
        private PDO $pdo,
        ?TierResidencyPolicy $residencyPolicy = null,
        private ?string $storageRoot = null,
        ?SqlOnDemandEvictionRepository $repo = null,
    ) {
        $this->residencyPolicy = $residencyPolicy ?? new TierResidencyPolicy($this->pdo);
        $this->repo = $repo ?? new SqlOnDemandEvictionRepository($this->pdo);
    }

    /**
     * Scrubs outbox `payload_json` and evicts eligible acknowledged records on `On-Demand` tiers.
     *
     * @param list<string> $ackedUuids
     */
    public function evictAfterOutboxAck(AppTier $tier, array $ackedUuids): int
    {
        $cleanUuids = array_values(array_unique(array_filter(array_map('trim', $ackedUuids))));
        $outboxTable = $tier->coreTable('sync_outbox');
        if ($cleanUuids === [] || !SqlTableSchemaHelper::tableExists($this->pdo, $outboxTable)) {
            return 0;
        }

        $isOnDemandTier = $this->residencyPolicy->isOnDemandTier($tier, $this->pdo);
        $items = $this->repo->loadAckedOutboxTargets($outboxTable, $cleanUuids);
        if ($isOnDemandTier) {
            $this->repo->scrubAckedOutboxPayloads($outboxTable, $cleanUuids);
            $this->repo->purgeConsumedOrExpiredNewsletterTokens($tier);
        }

        $evicted = 0;
        foreach ($items as $item) {
            $evicted += $this->tryEvictSingleTarget(
                $tier,
                $outboxTable,
                $item['module'],
                $item['record_id'],
                $isOnDemandTier
            );
        }

        return $evicted;
    }

    /**
     * Evicts a completed outbox row by numeric job ID (used by `ShopToCrmSyncOutboxWorker`).
     */
    public function evictAfterOutboxJobCompleted(AppTier $tier, int $jobId): int
    {
        $outboxTable = $tier->coreTable('sync_outbox');
        if ($jobId <= 0 || !SqlTableSchemaHelper::tableExists($this->pdo, $outboxTable)) {
            return 0;
        }

        $isOnDemandTier = $this->residencyPolicy->isOnDemandTier($tier, $this->pdo);
        $target = $this->repo->findOutboxTargetByJobId($outboxTable, $jobId, $isOnDemandTier);
        if ($isOnDemandTier) {
            $this->repo->purgeConsumedOrExpiredNewsletterTokens($tier);
        }

        return $target !== null
            ? $this->tryEvictSingleTarget($tier, $outboxTable, $target['module'], $target['record_id'], $isOnDemandTier)
            : 0;
    }

    /**
     * Synchronously evicts a specific hydration lease (e.g. on logout) and any orphaned records.
     */
    public function evictLeaseByUuid(AppTier $tier, string $leaseUuid): int
    {
        $cleanLease = trim($leaseUuid);
        $leasesTable = $tier->coreTable('ephemeral_leases');
        $leaseRecsTable = $tier->coreTable('ephemeral_lease_records');
        $ready = $cleanLease !== ''
            && SqlTableSchemaHelper::tableExists($this->pdo, $leasesTable)
            && SqlTableSchemaHelper::tableExists($this->pdo, $leaseRecsTable);
        if (!$ready) {
            return 0;
        }

        $boundRows = $this->repo->evictLeaseAndReturnBoundTargets($leasesTable, $leaseRecsTable, $cleanLease);
        $this->purgeEphemeralVaultDirectory($tier, $cleanLease);

        $outboxTable = $tier->coreTable('sync_outbox');
        $isOnDemandTier = $this->residencyPolicy->isOnDemandTier($tier, $this->pdo);
        $evicted = 0;
        foreach ($boundRows as $bound) {
            $evicted += $this->tryEvictSingleTarget(
                $tier,
                $outboxTable,
                $bound['module_name'],
                $bound['record_id'],
                $isOnDemandTier,
                forceIfEphemeral: true
            );
        }

        return $evicted;
    }

    /**
     * Evicts all active leases bound to an actor ID or session hash (invoked on logout or session termination).
     */
    public function evictLeasesForSessionOrActor(
        AppTier $tier,
        ?int $actorId,
        ?string $sessionIdHash = null,
    ): int {
        $leasesTable = $tier->coreTable('ephemeral_leases');
        $uuids = $this->repo->findActiveLeaseUuidsForActorOrSession($leasesTable, $actorId, $sessionIdHash);

        $evicted = 0;
        foreach ($uuids as $uuid) {
            $evicted += $this->evictLeaseByUuid($tier, $uuid);
        }

        return $evicted;
    }

    /**
     * Sweeps expired leases, ended sessions, and expired `ephemeral_expires_at` rows on an `On-Demand` tier.
     */
    public function sweepExpiredLeasesAndRecords(AppTier $tier): int
    {
        $nowMicro = gmdate(self::TS_MICRO);
        $nowSec = gmdate(self::TS_SEC);
        $evicted = $this->evictExpiredAndEndedSessionLeases($tier, $nowMicro);
        $isOnDemand = $this->residencyPolicy->isOnDemandTier($tier, $this->pdo);
        if ($isOnDemand) {
            $this->repo->purgeConsumedOrExpiredNewsletterTokens($tier);
        }

        $outboxTable = $tier->coreTable('sync_outbox');
        foreach (TierResidencyPolicy::orderedEvictableTablesForTier($tier) as $mod => $table) {
            foreach ($this->repo->findExpiredEphemeralRecordIds($table, $nowSec) as $id) {
                $evicted += $this->tryEvictSingleTarget(
                    $tier,
                    $outboxTable,
                    $mod,
                    $id,
                    $isOnDemand,
                    forceIfEphemeral: true
                );
            }
        }

        return $evicted;
    }

    private function evictExpiredAndEndedSessionLeases(AppTier $tier, string $nowMicro): int
    {
        $leasesTable = $tier->coreTable('ephemeral_leases');
        $sessionsTable = $tier->sessionsTable();
        $hasSessions = SqlTableSchemaHelper::tableExists($this->pdo, $sessionsTable);

        $evicted = 0;
        foreach ($this->repo->listActiveLeasesForSweep($leasesTable) as $row) {
            $expired = (string) ($row['expires_at'] ?? '') <= $nowMicro;
            $isSessionPrincipal = (string) ($row['principal_type'] ?? '') === 'authenticated_session';
            $ended = !$expired && $hasSessions && $isSessionPrincipal
                && $this->repo->isSessionEnded($sessionsTable, (string) ($row['session_id_hash'] ?? ''));
            if ($expired || $ended) {
                $evicted += $this->evictLeaseByUuid($tier, (string) $row['lease_uuid']);
            }
        }

        return $evicted;
    }

    private function tryEvictSingleTarget(
        AppTier $tier,
        string $outboxTable,
        string $rawModule,
        int $recordId,
        bool $isOnDemandTier,
        bool $forceIfEphemeral = false,
    ): int {
        $normMod = TierResidencyPolicy::normalizeModuleSlug($rawModule);
        $tableName = TierResidencyPolicy::resolveModuleTableName($tier, $normMod);
        $tableReady = $recordId > 0 && $tableName !== null && SqlTableSchemaHelper::tableExists($this->pdo, $tableName);
        if (!$tableReady) {
            return 0;
        }

        $eligible = ($isOnDemandTier || $forceIfEphemeral || $this->repo->isRowMarkedEphemeral($tableName, $recordId))
            && !$this->repo->hasActiveHydrationLease($tier, $normMod, $recordId)
            && !$this->repo->hasPendingOutboxEvents($outboxTable, $normMod, $recordId);

        return $eligible
            ? SyncExecutionContext::runLocalEviction(
                $normMod,
                $recordId,
                fn(): int => $this->executePhysicalDeleteOrOrderScrub($tier, $normMod, $tableName, $recordId)
            )
            : 0;
    }

    private function executePhysicalDeleteOrOrderScrub(
        AppTier $tier,
        string $normMod,
        string $tableName,
        int $recordId,
    ): int {
        $isOrder = in_array($normMod, ['orders', 'shop_orders', 'shop_order'], true);
        if ($isOrder && $this->repo->scrubPendingWebhookOrderIfUnsettled($tableName, $recordId)) {
            return 0;
        }
        $isContact = in_array($normMod, ['contacts', 'shop_contacts'], true);
        if ($isContact && $this->repo->isContactReferencedByOrders($tier, $recordId)) {
            return 0;
        }
        if ($normMod === 'ephemeral_shared_resources') {
            $this->deleteSharedResourceVaultBlob($tier, $tableName, $recordId);
        }

        return $this->repo->deleteRowById($tableName, $recordId);
    }

    private function deleteSharedResourceVaultBlob(AppTier $tier, string $tableName, int $recordId): void
    {
        $rel = $this->repo->fetchSharedResourceRelativePath($tableName, $recordId);
        if ($rel === null) {
            return;
        }
        $safeFile = SafeStoragePathResolver::resolve($this->resolveTierVaultStorageBase($tier), $rel);
        if ($safeFile !== null && is_file($safeFile)) {
            @unlink($safeFile);
        }
    }

    private function purgeEphemeralVaultDirectory(AppTier $tier, string $leaseUuid): void
    {
        if (preg_match('/^[0-9a-f-]{36}$/i', $leaseUuid) !== 1) {
            return;
        }
        $baseReal = realpath($this->resolveTierVaultStorageBase($tier));
        $dir = $baseReal !== false ? realpath($baseReal . DIRECTORY_SEPARATOR . strtolower($leaseUuid)) : false;
        if (
            $baseReal === false
            || $dir === false
            || !is_dir($dir)
            || !SafeStoragePathResolver::isWithinBoundary($baseReal, $dir)
        ) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $child = SafeStoragePathResolver::resolve($dir, $entry);
            if ($child !== null && is_file($child)) {
                @unlink($child);
            }
        }
        @rmdir($dir);
    }

    private function resolveTierVaultStorageBase(AppTier $tier): string
    {
        $root = rtrim($this->storageRoot ?? InstanceConfigPaths::rootDir(), '/\\');

        return $root . '/storage/' . $tier->folderName() . '/ephemeral_vault';
    }
}
