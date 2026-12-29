<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain contract probing live database storage footprint, table counts, connections, and buffer utilization.
 *
 * @package App\Modules\Panel\Server\About\Domain\Repository
 */
interface WorkloadDatabaseMetricsRepositoryInterface
{
    /**
     * Probes total database footprint (data + indexes in MB), index size (MB), and physical table count.
     *
     * @return array{total_mb: float, index_mb: float, table_count: int}
     */
    public function probeStorageSnapshot(): array;

    /**
     * Probes active and maximum configured SQL connection counts.
     *
     * @return array{active: int, max: int}
     */
    public function probeConnectionUsage(): array;

    /**
     * Probes InnoDB buffer pool active data bytes and configured pool capacity bytes.
     *
     * @return array{used_bytes: int, total_bytes: int}
     */
    public function probeInnodbBufferUsage(): array;
}
