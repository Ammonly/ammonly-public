<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Strategy contract for modular cross-tier entity synchronization handlers.
 *
 * Unifies synchronous API dispatch, async retry queue execution, CRON workers, and entity lifecycle hooks.
 *
 * @package App\Core\Sync\Domain\Contract
 */
interface SyncTargetHandlerInterface
{
    /**
     * Determines whether this handler owns replication for the given source tier, module, and operation.
     */
    public function supports(string $sourceTier, string $moduleName, string $operation): bool;

    /**
     * Executes synchronization for a single record.
     *
     * @return array<string, mixed> Structured sync status envelope (`status`, `target_record_id`, `error`, etc.).
     */
    public function sync(
        string $sourceTier,
        string $moduleName,
        int $recordId,
        ?int $profileId = null,
        string $operation = 'update'
    ): array;
}
