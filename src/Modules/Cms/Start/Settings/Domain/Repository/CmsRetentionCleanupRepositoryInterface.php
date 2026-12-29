<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain repository contract for GDPR & operational storefront retention cleanup batches.
 */
interface CmsRetentionCleanupRepositoryInterface
{
    /**
     * Prunes expired authenticated and guest sessions using schema-cached column capability checks.
     */
    public function pruneExpiredSessions(
        int $sessionCutoff,
        int $guestCutoff,
        int $batchSize = 1000,
        int $maxBatches = 50,
    ): int;

    /**
     * Deletes expired rows from a tier table suffix in bounded batches.
     *
     * @param array<string, int|string> $params
     */
    public function pruneByCutoff(
        string $tableSuffix,
        string $whereClause,
        array $params,
        int $batchSize = 1000,
        int $maxBatches = 50,
    ): int;

    /**
     * Clears expired abandoned-cart recovery tokens without deleting active carts.
     */
    public function clearExpiredCartRecoveryTokens(int $nowTimestamp): int;

    /**
     * Atomically prunes unverified guest shell accounts lacking orders or open inquiry threads.
     */
    public function pruneUnverifiedGuestsAtomically(
        string $cutoffDatetime,
        int $batchSize = 1000,
        int $maxBatches = 50,
    ): int;
}
