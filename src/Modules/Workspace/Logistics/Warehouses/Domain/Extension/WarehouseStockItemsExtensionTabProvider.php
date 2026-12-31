<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\Warehouses\Domain\Extension;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Extension\ModuleExtensionTabProviderInterface;

/**
 * Provides the interactive center-column stock assortment view on the `warehouses` 360° Record Workspace.
 */
final readonly class WarehouseStockItemsExtensionTabProvider implements ModuleExtensionTabProviderInterface
{
    public function supports(string $moduleName): bool
    {
        return strtolower(trim($moduleName)) === 'warehouses';
    }

    /** @return array<int, array<string, mixed>> */
    public function getTabs(string $moduleName, string $moduleType): array
    {
        if (!$this->supports($moduleName) || $moduleType !== 'crud') {
            return [];
        }

        return [[
            'id'                  => 'warehouse_stock_items',
            'label'               => 'Stock Assortment',
            'category'            => 'logistics',
            'icon'                => 'bi bi-box-seam',
            'partial'             => 'engine/partials/warehouse_360_stock_items.twig',
            'has_add'             => false,
            'add_title'           => '',
            'views'               => ['detail'],
            'available_on_create' => false,
        ]];
    }
}
