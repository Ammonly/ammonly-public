<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Domain\Service\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Server\Debugging\Domain\Model\LogEntryDto;
use App\Modules\Panel\Server\Debugging\Domain\Model\LogQueryFilter;

/**
 * Contract for sandboxed per-tier log reading, searching, and maintenance.
 *
 * @package App\Modules\Panel\Server\Debugging\Domain\Service\Contract
 */
interface TierLogReaderServiceInterface
{
    /**
     * Retrieves parsed log entries matching criteria from target tier log file.
     *
     * @param AppTier $tier Architectural tier.
     * @param LogQueryFilter $filter Search and pagination criteria.
     * @return array<int, LogEntryDto> Extracted entries.
     */
    public function getLogEntries(AppTier $tier, LogQueryFilter $filter): array;

    /**
     * Counts total deduplicated log entries matching criteria in the target tier.
     *
     * @param AppTier $tier Architectural tier.
     * @param LogQueryFilter $filter Search criteria.
     * @return int Matching deduplicated entry count.
     */
    public function countLogEntries(AppTier $tier, LogQueryFilter $filter): int;

    /**
     * Directly locates single error log entry by its production Error Reference ID.
     *
     * @param AppTier $tier Architectural tier.
     * @param string $errorId Error identifier string.
     * @param string|null $filename Target filename, or default php_errors.log.
     * @return LogEntryDto|null Entry if found, null otherwise.
     */
    public function findEntryByErrorId(AppTier $tier, string $errorId, ?string $filename = null): ?LogEntryDto;

    /**
     * Truncates log file content to zero bytes safely.
     *
     * @param AppTier $tier Architectural tier.
     * @param string $filename Target log filename.
     * @return bool True if truncated successfully.
     */
    public function clearLogFile(AppTier $tier, string $filename): bool;

    /**
     * Resolves absolute, strictly sandboxed filesystem path for log file download.
     *
     * @param AppTier $tier Architectural tier.
     * @param string $filename Target log filename.
     * @return string Validated absolute path.
     */
    public function getLogFilePath(AppTier $tier, string $filename): string;

    /**
     * Returns list of permitted log filenames.
     *
     * @return array<int, string> Allowed log file names.
     */
    public function getAllowedLogFilenames(): array;
}
