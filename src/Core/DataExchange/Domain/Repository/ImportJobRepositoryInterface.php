<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain Repository Contract for Background Data Import Jobs.
 *
 * @package App\Core\DataExchange\Domain\Repository
 */
interface ImportJobRepositoryInterface
{
    /**
     * Finds import job tracking record by primary ID.
     *
     * @param int $jobId Primary key ID.
     * @return array<string, mixed>|null Job dictionary or null if not found.
     */
    public function findById(int $jobId): ?array;

    /**
     * Creates new pending import job tracking record.
     *
     * @param string   $moduleName Target module name.
     * @param string   $filePath   Local path to uploaded import file.
     * @param int|null $userId     User ID initiating the import.
     * @return int Inserted job ID.
     */
    public function createJob(string $moduleName, string $filePath, ?int $userId): int;
}
