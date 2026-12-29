<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Model\ImportResultDto;

/**
 * Domain Repository Contract for Background Data Import Jobs and Worker Execution State.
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

    /**
     * Updates processed row progress counter on an active import job.
     */
    public function updateProgress(int $jobId, int $processedRows): void;

    /**
     * Persists terminal or intermediate status and bounded error summary for an import job.
     *
     * @param list<array{row: int, message: string}> $fallbackErrors
     */
    public function updateCompletionStatus(
        int $jobId,
        string $status,
        ?ImportResultDto $result = null,
        array $fallbackErrors = [],
    ): void;

    /**
     * Loads authoritative active-tier user identity attributes (`is_superuser`, `profile_id`,
     * `access_id`, `special_access`, optional `company_id`) for background worker verification.
     *
     * @return array<string, mixed>|null
     */
    public function findAuthoritativeActorRow(int $userId): ?array;

    /**
     * Checks whether the active tier's `core_profile_modules` authorization table is present.
     */
    public function hasProfileModulesTable(): bool;
}
