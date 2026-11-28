<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Widget Aggregation Data Service Interface.
 *
 * Contract for computing Chart.js aggregated datasets from analytical module data.
 *
 * @package App\Core\Grid\Widget\Application
 */
interface WidgetAggregationDataServiceInterface
{
    /**
     * Computes Chart.js compatible aggregated data structure for a given widget configuration.
     *
     * @param array<string, mixed> $params  Widget parameters JSON array.
     * @param PermissionContext   $context Current actor security context.
     * @return array{labels: list<string>, datasets: list<array<string, mixed>>} Chart.js data object.
     */
    public function computeChartData(array $params, PermissionContext $context): array;
}
