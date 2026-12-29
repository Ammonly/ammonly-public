<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Synchronization Orchestrator Service Contract.
 *
 * @package App\Core\Sync\Application\Service
 */
interface SyncOrchestratorServiceInterface
{
    /**
     * Synchronizes a single record between tiers strictly via REST API.
     *
     * @param string   $sourceTier   Origin tier ('workspace' or 'helpdesk').
     * @param string   $sourceModule Entity module machine name.
     * @param int      $recordId     Source entity primary key.
     * @param int|null $profileId    Optional sync profile override.
     * @param string   $operation    Action type ('create', 'update', 'delete').
     * @return array<string, mixed>
     */
    public function syncRecord(
        string $sourceTier,
        string $sourceModule,
        int    $recordId,
        ?int   $profileId = null,
        string $operation = 'update'
    ): array;

    /**
     * Retries a previously failed synchronization request.
     *
     * @param int $auditId Audit record primary key ID.
     * @return array<string, mixed>
     */
    public function retrySync(int $auditId): array;
}
