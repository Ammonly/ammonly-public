<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Storage\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for per-tier supervised file action audit records and atomic download tracking.
 *
 * @package App\Core\Storage\Domain\Repository
 */
interface TierFileStorageRepositoryInterface
{
    /**
     * Inserts a file generation or action audit entry into `{prefix}logs_audit_actions_records`.
     *
     * @param list<int> $recordIds
     * @param array{
     *     file_type: string|null,
     *     filename: string|null,
     *     physical_path: string|null,
     *     download_hash: string|null,
     *     actor_id: int|null,
     *     ip_address: string,
     *     request_id: string|null
     * } $meta
     */
    public function insertActionAuditRecord(
        string $tablePrefix,
        int $tierId,
        string $moduleName,
        string $actionName,
        array $recordIds,
        array $meta,
    ): int;

    /**
     * Finds a supervised file audit record by 64-char hex download hash within `{prefix}logs_audit_actions_records`.
     *
     * @return array<string, mixed>|null
     */
    public function findByDownloadHash(string $tablePrefix, string $hash): ?array;

    /**
     * Atomically locks and increments download counters for a supervised file hash inside a transaction.
     *
     * @return array<string, mixed>|null
     */
    public function recordDownloadAtomically(string $tablePrefix, string $hash, int $userId): ?array;
}
