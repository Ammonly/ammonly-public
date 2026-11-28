<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;

/**
 * Extension contract for prefix repositories supporting isolated counters per sub-series
 * (e.g., separate gapless numbering for `INV/COMP/00001` vs `INV/PERS/00001`).
 */
interface SeriesAwarePrefixRepositoryInterface extends PrefixRepositoryInterface
{
    /**
     * Atomically acquires and increments the next sequence number for a specific sub-series key.
     *
     * @param int               $prefixId  Parent prefix rule primary key.
     * @param string            $seriesKey Resolved static+field sub-series discriminator (e.g. `INV/COMP`).
     * @param DateTimeImmutable $now       Current timestamp for period reset evaluation.
     * @return int Allocated sequence number for the sub-series.
     */
    public function acquireNextSeriesNumber(int $prefixId, string $seriesKey, DateTimeImmutable $now): int;
}
