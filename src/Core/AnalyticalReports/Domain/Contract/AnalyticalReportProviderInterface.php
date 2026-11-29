<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\AnalyticalReports\Domain\Model\AnalyticalReportDefinition;

/**
 * Contract implemented by workload tiers, core modules, or extension overlays
 * to register declarative parameterized analytical reports.
 *
 * @package App\Core\AnalyticalReports\Domain\Contract
 */
interface AnalyticalReportProviderInterface
{
    /**
     * Returns declarative analytical report definitions or array manifests.
     *
     * @return iterable<int|string, AnalyticalReportDefinition|array<string, mixed>>
     */
    public function getReports(): iterable;
}
