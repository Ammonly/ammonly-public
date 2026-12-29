<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain contract probing live SQL server scalar variables and connectivity metrics.
 */
interface SqlServerMetricsProbeInterface
{
    /**
     * Queries the live scalar SQL server metric corresponding to `$requirementKey`.
     */
    public function probeScalarMetric(string $requirementKey): ?string;
}
