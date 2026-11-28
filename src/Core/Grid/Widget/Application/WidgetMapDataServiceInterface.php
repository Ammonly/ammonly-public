<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Widget Map Data Service Interface.
 *
 * Contract for resolving geographic coordinates, address sources, and point datasets
 * for interactive Gridstack map widgets across direct and relational modules.
 *
 * @package App\Core\Grid\Widget\Application
 */
interface WidgetMapDataServiceInterface
{
    /**
     * Resolves all eligible geographic data sources for the specified module.
     * Checks both direct module coordinates and foreign-key relation references.
     *
     * @param string            $moduleName Module machine name.
     * @param PermissionContext $context    Actor security context.
     * @return list<array<string, mixed>> Available geo sources.
     */
    public function resolveGeoSources(string $moduleName, PermissionContext $context): array;

    /**
     * Computes mapped coordinate points, bounding center, and zoom level for the widget.
     *
     * @param array<string, mixed> $params  Widget runtime configuration parameters.
     * @param PermissionContext   $context Actor security context.
     * @return array{
     *     points: list<array<string, mixed>>,
     *     center: array{latitude: float, longitude: float},
     *     zoom: int,
     *     total_count: int,
     *     module_name: string
     * } Mapped dataset structure.
     */
    public function computeMapData(array $params, PermissionContext $context): array;
}
