<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Pdf\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain Repository Contract for Batch PDF Generation Queue.
 *
 * @package App\Modules\Pdf\Domain\Repository
 */
interface PdfQueueRepositoryInterface
{
    /**
     * Inserts new batch queue entry into database.
     *
     * @param int        $templateId  Template ID.
     * @param string     $module      Module name.
     * @param array<int> $recordIds   Record IDs.
     * @param int        $totalCount  Total records.
     * @param int        $createdBy   Authenticated user ID who queued the batch.
     * @param int        $actorTierId Tier ID in which the batch was queued.
     * @return int Inserted queue ID.
     */
    public function enqueue(
        int $templateId,
        string $module,
        array $recordIds,
        int $totalCount,
        int $createdBy = 1,
        int $actorTierId = 3
    ): int;

    /**
     * Fetches job record by ID.
     *
     * @param int $queueId Queue ID.
     * @return array<string, mixed>|null Job record dictionary or null.
     */
    public function findById(int $queueId): ?array;

    /**
     * Fetches job record by random download hash.
     *
     * @param string $downloadHash 64-character hex download hash.
     * @return array<string, mixed>|null Job record dictionary or null.
     */
    public function findByDownloadHash(string $downloadHash): ?array;
}
