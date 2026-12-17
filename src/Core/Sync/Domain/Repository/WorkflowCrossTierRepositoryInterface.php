<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;

/**
 * Persistence contract for high-throughput cross-tier Workflow synchronization.
 *
 * @package App\Core\Sync\Domain\Repository
 */
interface WorkflowCrossTierRepositoryInterface
{
    /**
     * Executes a callback inside a single database transaction.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function runInTransaction(callable $callback): mixed;

    public function tableExists(string $table): bool;

    /**
     * @return list<string>
     */
    public function getColumns(string $table): array;

    /**
     * Fetches rows from a whitelisted table using strictly parameterized equality/null criteria
     * and optional keyset cursor pagination (`id > :afterId LIMIT :limit`).
     *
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
    ): array;

    /**
     * Fetches active CRM companies eligible for Helpdesk synchronization.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchEligibleCrmCompanies(bool $checkHelpdeskFlag, int $afterId = 0, int $limit = 0): array;

    /**
     * Fetches active public (non-internal) CRM comments eligible for Helpdesk synchronization.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchPublicCrmComments(bool $checkInternalFlag, int $afterId = 0, int $limit = 0): array;

    /**
     * @return array<int, array{target_id: int, hash: string}>
     */
    public function preloadIdentityMap(string $sTier, string $sMod, string $tTier, string $tMod): array;

    /**
     * @return array<string, int>
     */
    public function preloadUniqueLookup(string $table, string $column): array;

    public function findByUniqueColumn(string $table, string $column, string $value): ?int;

    /**
     * @param list<string>         $tableColumns
     * @param array<string, mixed> $payload
     */
    public function upsertRecord(string $table, array $tableColumns, array $payload, ?int $existingId): int;

    public function markCompanyHelpdeskSyncedAt(int $crmCompanyId, string $timestamp): void;

    public function persistSyncCorrelation(
        SyncIdentityMapPayloadDto $correlation,
        string $ruleExpression
    ): void;

    public function resolveDefaultCategoryTemplateId(): ?int;

    public function rebuildCategoryNestedSet(): void;

    public function resolveActiveSyncWorkflowId(string $targetTier, int $defaultId): ?int;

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
    ): void;
}
