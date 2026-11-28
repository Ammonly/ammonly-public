<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Persistence contract for tamper-evident HMAC-SHA256 hash-chained action audit records (`#119`).
 *
 * @package App\Core\Audit\Domain\Repository
 */
interface ActionAuditChainRepositoryInterface
{
    /**
     * Fetches the latest 64-character hexadecimal `record_hash` stored on the tier, or `null` if none exists.
     */
    public function findLatestRecordHash(AppTier $tier): ?string;

    /**
     * Appends a hash-chained action audit row to `{prefix}logs_audit_actions_records`.
     *
     * @param array<string, int|string|null> $entry
     */
    public function insertAuditRecord(AppTier $tier, array $entry): void;

    /**
     * Atomically locks the chain tail (`FOR UPDATE` / advisory lock inside a transaction),
     * invokes `$entryBuilder` with the latest `record_hash` (or `null`), inserts the built row,
     * and returns the committed `record_hash`.
     *
     * @param callable(?string): array<string, int|string|null> $entryBuilder
     */
    public function appendChainedRecord(AppTier $tier, callable $entryBuilder): string;

    /**
     * Fetches ordered hash-chained action audit rows for integrity verification, or `null` on query failure.
     *
     * @return list<array<string, mixed>>|null
     */
    public function fetchChainedRecords(AppTier $tier, int $limit): ?array;
}
