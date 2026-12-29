<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain persistence contract for DAV integration configuration, user account lookup, and push queue dispatch.
 */
interface DavAccountAndQueueRepositoryInterface
{
    /**
     * Resolves the active integration `api_url` for the given DAV driver code, or empty string when inactive.
     */
    public function findActiveIntegrationApiUrl(string $driver): string;

    /**
     * Lists active non-AI users enabled for DAV synchronization.
     *
     * @return list<array{id: int, dav_account: string}>
     */
    public function listActiveDavUserRows(): array;

    /**
     * Resolves the explicit `dav_account` principal configured on an active user record, or null when disabled.
     */
    public function findExplicitUserDavAccount(int $userId): ?string;

    /**
     * Looks up the active user mailbox credential row when the user mailboxes schema is present.
     *
     * @return array{has_mailbox_schema: bool, row: array{id: int, email: string, password: string}|null}
     */
    public function findOwnedMailboxCipherLookup(int $userId, string $explicitDavAccount): array;

    /**
     * Resolves the persisted `owner` user ID for an active record (`special_access = 1`) in a DAV-synced module.
     */
    public function resolveActiveRecordOwnerId(string $moduleName, int $recordId): int;

    /**
     * Enqueues a pending DAV push job into `{prefix}mod_queue_records` and returns the inserted job ID.
     */
    public function enqueuePushJob(string $jobType, string $label, string $payloadJson, int $actorUserId): int;
}
