<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for per-module `{records_table}_reads` watermarks and timeline calendar date updates.
 */
interface RecordTimelineReadRepositoryInterface
{
    public function fetchWatermark(string $prefix, string $moduleName, int $recordId, int $userId): ?string;

    public function upsertWatermark(
        string $prefix,
        string $moduleName,
        int $recordId,
        int $userId,
        string $stamp,
    ): ?string;

    /**
     * @return array<string, array{module: string, id: int}>
     */
    public function fetchCompanionRelationTargets(string $prefix, string $moduleName, int $recordId): array;

    public function updateCalendarEventDates(string $calTable, int $eventId, string $startFmt, string $endFmt): void;
}
