<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Repository\WorkflowCrossTierRepositoryInterface;
use App\Core\Sync\Infrastructure\Repository\SqlWorkflowCrossTierRepository;
use PDO;

/**
 * High-performance persistence bridge for cross-tier Workflow synchronization.
 *
 * Optimization features:
 * - Bulk identity-map preloading (`preloadIdentityMap`) eliminating N+1 `SELECT` queries per row.
 * - Bulk unique-key preloading (`preloadUniqueLookup`) eliminating N+1 lookup queries per row.
 * - SHA-256 delta-hash short-circuiting (`isUnchangedDelta`) skipping redundant DB writes.
 * - Single-transaction batch wrapping via `WorkflowCrossTierRepositoryInterface`.
 *
 * @package App\Core\Sync\Application\Service
 */
final class WorkflowCrossTierPersistenceBridge
{
    private readonly WorkflowCrossTierRepositoryInterface $repository;

    /**
     * @var array<string, array<int, array{target_id: int, hash: string}>>
     */
    private array $identityMapCache = [];

    public function __construct(
        WorkflowCrossTierRepositoryInterface|PDO $repositoryOrPdo
    ) {
        $this->repository = $repositoryOrPdo instanceof WorkflowCrossTierRepositoryInterface
            ? $repositoryOrPdo
            : new SqlWorkflowCrossTierRepository($repositoryOrPdo);
    }

    /**
     * @param array<string, int|float|string|bool|null> $criteria
     * @return list<array<string, mixed>>
     */
    public function fetchRows(
        string $table,
        array $criteria = [],
        string $orderByColumn = 'id',
        string $orderDirection = 'ASC',
        int $afterId = 0,
        int $limit = 0
    ): array {
        return $this->repository->fetchRows($table, $criteria, $orderByColumn, $orderDirection, $afterId, $limit);
    }

    /**
     * Streams rows in bounded keyset cursor batches (`WHERE id > :afterId ORDER BY id ASC LIMIT :batchSize`).
     *
     * @param array<string, int|float|string|bool|null> $criteria
     * @return iterable<int, array<string, mixed>>
     */
    public function iterateRowsKeyset(string $table, array $criteria = [], int $batchSize = 500): iterable
    {
        $afterId = 0;
        $safeBatch = max(1, $batchSize);
        while (true) {
            $batch = $this->repository->fetchRows($table, $criteria, 'id', 'ASC', $afterId, $safeBatch);
            if ($batch === []) {
                break;
            }
            $maxId = $afterId;
            foreach ($batch as $row) {
                $rowId = (int) ($row['id'] ?? 0);
                if ($rowId > $maxId) {
                    $maxId = $rowId;
                }
                yield $row;
            }
            if (count($batch) < $safeBatch || $maxId <= $afterId) {
                break;
            }
            $afterId = $maxId;
        }
    }

    /** @return list<array<string, mixed>> */
    public function fetchEligibleCrmCompanies(bool $checkHelpdeskFlag, int $afterId = 0, int $limit = 0): array
    {
        return $this->repository->fetchEligibleCrmCompanies($checkHelpdeskFlag, $afterId, $limit);
    }

    /** @return iterable<int, array<string, mixed>> */
    public function iterateEligibleCrmCompaniesKeyset(bool $checkHelpdeskFlag, int $batchSize = 500): iterable
    {
        $afterId = 0;
        $safeBatch = max(1, $batchSize);
        while (true) {
            $batch = $this->repository->fetchEligibleCrmCompanies($checkHelpdeskFlag, $afterId, $safeBatch);
            if ($batch === []) {
                break;
            }
            $maxId = $afterId;
            foreach ($batch as $row) {
                $rowId = (int) ($row['id'] ?? 0);
                if ($rowId > $maxId) {
                    $maxId = $rowId;
                }
                yield $row;
            }
            if (count($batch) < $safeBatch || $maxId <= $afterId) {
                break;
            }
            $afterId = $maxId;
        }
    }

    /** @return list<array<string, mixed>> */
    public function fetchPublicCrmComments(bool $checkInternalFlag, int $afterId = 0, int $limit = 0): array
    {
        return $this->repository->fetchPublicCrmComments($checkInternalFlag, $afterId, $limit);
    }

    /** @return iterable<int, array<string, mixed>> */
    public function iteratePublicCrmCommentsKeyset(bool $checkInternalFlag, int $batchSize = 500): iterable
    {
        $afterId = 0;
        $safeBatch = max(1, $batchSize);
        while (true) {
            $batch = $this->repository->fetchPublicCrmComments($checkInternalFlag, $afterId, $safeBatch);
            if ($batch === []) {
                break;
            }
            $maxId = $afterId;
            foreach ($batch as $row) {
                $rowId = (int) ($row['id'] ?? 0);
                if ($rowId > $maxId) {
                    $maxId = $rowId;
                }
                yield $row;
            }
            if (count($batch) < $safeBatch || $maxId <= $afterId) {
                break;
            }
            $afterId = $maxId;
        }
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function runInTransaction(callable $callback): mixed
    {
        return $this->repository->runInTransaction($callback);
    }

    public function tableExists(string $table): bool
    {
        return $this->repository->tableExists($table);
    }

    /** @return list<string> */
    public function getColumns(string $table): array
    {
        return $this->repository->getColumns($table);
    }

    public function buildSelectColumnsSql(string $table): string
    {
        $cols = $this->getColumns($table);
        return $cols !== [] ? ('`' . implode('`, `', $cols) . '`') : '`id`';
    }

    /**
     * @return array<int, array{target_id: int, hash: string}>
     */
    public function preloadIdentityMap(string $sTier, string $sMod, string $tTier, string $tMod): array
    {
        $cacheKey = "{$sTier}:{$sMod}:{$tTier}:{$tMod}";
        if (isset($this->identityMapCache[$cacheKey])) {
            return $this->identityMapCache[$cacheKey];
        }

        return $this->identityMapCache[$cacheKey] = $this->repository->preloadIdentityMap($sTier, $sMod, $tTier, $tMod);
    }

    /** @return array<string, int> */
    public function preloadUniqueLookup(string $table, string $column): array
    {
        return $this->repository->preloadUniqueLookup($table, $column);
    }

    public function findTargetId(string $sTier, string $sMod, int $sId, string $tTier, string $tMod): ?int
    {
        $map = $this->preloadIdentityMap($sTier, $sMod, $tTier, $tMod);

        return $map[$sId]['target_id'] ?? null;
    }

    /**
     * Computes deterministic SHA-256 payload hash for O(1) delta comparison.
     *
     * @param array<string, mixed> $payload
     */
    public function computePayloadHash(array $payload): string
    {
        unset($payload['helpdesk_synced_at'], $payload['updated_at']);
        ksort($payload);

        return hash('sha256', (string) json_encode($payload));
    }

    /**
     * Checks if the source record's payload hash is identical to the last synchronized version.
     *
     * @param array<string, mixed> $payload
     */
    public function isUnchangedDelta(
        string $sTier,
        string $sMod,
        int $sId,
        string $tTier,
        string $tMod,
        array $payload
    ): bool {
        $map = $this->preloadIdentityMap($sTier, $sMod, $tTier, $tMod);
        if (!isset($map[$sId]) || $map[$sId]['target_id'] <= 0 || $map[$sId]['hash'] === '') {
            return false;
        }

        return hash_equals($map[$sId]['hash'], $this->computePayloadHash($payload));
    }

    public function findByUniqueColumn(string $table, string $column, string $value): ?int
    {
        return $this->repository->findByUniqueColumn($table, $column, $value);
    }

    /**
     * @param list<string>         $tableColumns
     * @param array<string, mixed> $payload
     */
    public function upsertRecord(string $table, array $tableColumns, array $payload, ?int $existingId): int
    {
        return $this->repository->upsertRecord($table, $tableColumns, $payload, $existingId);
    }

    public function markCompanyHelpdeskSyncedAt(int $crmCompanyId, string $timestamp): void
    {
        $this->repository->markCompanyHelpdeskSyncedAt($crmCompanyId, $timestamp);
    }

    /**
     * @param SyncIdentityMapPayloadDto $correlation
     * @param array<string, mixed>      $payload
     * @param string                    $ruleExpression
     */
    public function recordSyncCorrelation(
        SyncIdentityMapPayloadDto $correlation,
        array $payload,
        string $ruleExpression
    ): void {
        $hash = $this->computePayloadHash($payload);
        $cacheKey = "{$correlation->sourceTier}:{$correlation->sourceModule}:"
            . "{$correlation->targetTier}:{$correlation->targetModule}";
        $this->preloadIdentityMap(
            $correlation->sourceTier,
            $correlation->sourceModule,
            $correlation->targetTier,
            $correlation->targetModule
        );
        $enriched = new SyncIdentityMapPayloadDto(
            profileId: $correlation->profileId,
            sourceTier: $correlation->sourceTier,
            sourceModule: $correlation->sourceModule,
            sourceRecordId: $correlation->sourceRecordId,
            targetTier: $correlation->targetTier,
            targetModule: $correlation->targetModule,
            targetRecordId: $correlation->targetRecordId,
            sourceVersionHash: $hash,
            targetVersionHash: $hash
        );
        $this->repository->persistSyncCorrelation($enriched, $ruleExpression);
        $this->identityMapCache[$cacheKey][$correlation->sourceRecordId] = [
            'target_id' => $correlation->targetRecordId,
            'hash'      => $hash,
        ];
    }

    public function resolveDefaultCategoryTemplateId(): ?int
    {
        return $this->repository->resolveDefaultCategoryTemplateId();
    }

    public function rebuildCategoryNestedSet(): void
    {
        $this->repository->rebuildCategoryNestedSet();
    }

    public function resolveActiveSyncWorkflowId(string $targetTier, int $defaultId): ?int
    {
        return $this->repository->resolveActiveSyncWorkflowId($targetTier, $defaultId);
    }

    /**
     * @param array<string, int> $stats
     * @param list<string>       $declarativeRules
     */
    public function recordWorkflowExecution(
        int $workflowId,
        string $direction,
        array $stats,
        int $durationMs,
        array $declarativeRules
    ): void {
        $this->repository->recordWorkflowExecution($workflowId, $direction, $stats, $durationMs, $declarativeRules);
    }
}
