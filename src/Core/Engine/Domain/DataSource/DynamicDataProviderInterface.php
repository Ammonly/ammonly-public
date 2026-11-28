<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\DataSource;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\GridRequest;
use App\Core\Grid\GridResult;

/**
 * Dynamic Data Provider Interface.
 *
 * Contract for non-table/virtual modules providing DataGrid datasets
 * with in-memory or programmatic filtering, sorting, and pagination.
 *
 * @package App\Core\Engine\Domain\DataSource
 */
interface DynamicDataProviderInterface
{
    /**
     * Checks if this data provider supports the specified module.
     *
     * @param string $moduleName Machine name of the module.
     * @return bool True if provider handles the module.
     */
    public function supports(string $moduleName): bool;

    /**
     * Fetches paginated, filtered, and sorted GridResult for the dynamic module.
     *
     * @param ModuleMetadata    $module   Target dynamic module metadata.
     * @param GridRequest       $request  Sort, pagination, and filter parameters.
     * @param PermissionContext $context  Current user security context.
     * @param int|null          $filterId Optional filter ID.
     * @return GridResult Calculated DataGrid result.
     */
    public function fetchList(
        ModuleMetadata    $module,
        GridRequest       $request,
        PermissionContext $context,
        ?int              $filterId = null
    ): GridResult;

    /**
     * Fetches faceted filter options for dynamic module columns.
     *
     * @param ModuleMetadata    $module  Target dynamic module metadata.
     * @param PermissionContext $context Current user security context.
     * @return array<string, array<int, array{id: int|string, label: string}>> Faceted options map.
     */
    public function fetchFacetedFilterOptions(
        ModuleMetadata    $module,
        PermissionContext $context
    ): array;
}
