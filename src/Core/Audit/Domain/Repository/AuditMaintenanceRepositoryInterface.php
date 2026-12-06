<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for audit log retention pruning and cryptographic hash-chain inspection.
 *
 * @package App\Core\Audit\Domain\Repository
 */
interface AuditMaintenanceRepositoryInterface
{
    /** @var list<string> Strict allowlist of unprefixed audit tables eligible for hash-chain verification. */
    public const array ALLOWED_CHAIN_TABLES = [
        'logs_audit_create_records',
        'logs_audit_update_records',
        'logs_audit_delete_records',
    ];

    /** @var list<string> Strict allowlist of unprefixed audit/security tables eligible for retention pruning. */
    public const array ALLOWED_PRUNE_TABLES = [
        'logs_audit_create_records',
        'logs_audit_read_records',
        'logs_audit_update_records',
        'logs_audit_delete_records',
        'logs_audit_actions_records',
        'logs_audit_guest_records',
        'logs_security_records',
        'logs_user_auth_records',
        'mod_user_sessions',
        ...self::SYNC_TRANSPORT_TABLES,
    ];

    /**
     * Technical cross-tier transport tables. Only rows in a terminal state are ever pruned, so a pending or
     * in-flight event can never be lost to retention.
     */
    public const array SYNC_TRANSPORT_TABLES = [
        'core_sync_outbox',
        'core_sync_inbox',
        'core_sync_queue_records',
    ];

    /**
     * Prunes rows in an allowlisted audit/security table older than the cutoff date in bounded batches.
     */
    public function pruneTable(string $table, string $cutoffDate, ?string $prefixOverride = null): int;

    /**
     * Fetches the latest `record_hash` from an allowlisted audit table, or returns the genesis hash.
     */
    public function fetchLatestHash(string $tableName, string $genesisHash, ?string $prefixOverride = null): string;

    /**
     * Fetches ordered audit records from an allowlisted table for hash-chain verification.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchChainRecords(string $tableName, int $limit, ?string $prefixOverride = null): array;
}
