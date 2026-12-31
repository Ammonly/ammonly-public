<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\Warehouses\Domain\Extension;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Extension\ModuleExtensionTabProviderInterface;

/**
 * Provides the "Warehouse Stock" detail tab on all three catalog modules (`products`, `services`, `digitals`).
 */
final readonly class CatalogWarehouseStockExtensionTabProvider implements ModuleExtensionTabProviderInterface
{
    private const array SUPPORTED_MODULES = ['products', 'services', 'digitals'];

    public function supports(string $moduleName): bool
    {
        return in_array(strtolower(trim($moduleName)), self::SUPPORTED_MODULES, true);
    }

    /** @return array<int, array<string, mixed>> */
    public function getTabs(string $moduleName, string $moduleType): array
    {
        if (!$this->supports($moduleName) || $moduleType !== 'crud') {
            return [];
        }

        return [[
            'id'                  => 'warehouse_stock',
            'label'               => 'Warehouse Stock',
            'category'            => 'logistics',
            'icon'                => 'bi bi-boxes',
            'partial'             => 'engine/partials/catalog_warehouse_stock_tab.twig',
            'has_add'             => false,
            'add_title'           => '',
            'views'               => ['detail'],
            'available_on_create' => false,
        ]];
    }
}
