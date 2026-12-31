<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Catalog;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiAccessLevel;
use App\Core\Api\Domain\Model\ApiMethodDefinition;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Baseline Logistics & Purchase Orders OpenAPI 3.1 Method Registrar.
 */
final class BaselineLogisticsMethodRegistrar
{
    public static function register(ApiMethodCatalog $catalog): void
    {
        $workspaceTiers = array_values(array_filter(
            AppTier::cases(),
            static fn(AppTier $t): bool => TierAccessPolicy::hasCapability($t, 'sales_conversions')
        ));

        $catalog->register(new ApiMethodDefinition(
            'logistics.catalog.warehouse_stock',
            'GET',
            '/api/v1/logistics/catalog/{itemType}/{id}/warehouse-stock',
            'Warehouses',
            accessLevel: ApiAccessLevel::Authenticated,
            allowedTiers: $workspaceTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'logistics.warehouses.stock_items',
            'GET',
            '/api/v1/logistics/warehouses/{id}/stock-items',
            'Warehouses',
            accessLevel: ApiAccessLevel::Authenticated,
            allowedTiers: $workspaceTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'logistics.conversions.create',
            'POST',
            '/api/v1/logistics/conversions/{sourceModule}/{id}',
            'Warehouses',
            accessLevel: ApiAccessLevel::Authenticated,
            allowedTiers: $workspaceTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'logistics.conversions.create_target',
            'POST',
            '/api/v1/logistics/conversions/{sourceModule}/{id}/{targetModule}',
            'Warehouses',
            accessLevel: ApiAccessLevel::Authenticated,
            allowedTiers: $workspaceTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'logistics.purchase_orders.reorder_preview',
            'GET',
            '/api/v1/logistics/purchase-orders/reorder-preview',
            'PurchaseOrders',
            accessLevel: ApiAccessLevel::Authenticated,
            allowedTiers: $workspaceTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'logistics.purchase_orders.from_catalog',
            'POST',
            '/api/v1/logistics/purchase-orders/from-catalog',
            'PurchaseOrders',
            accessLevel: ApiAccessLevel::Authenticated,
            allowedTiers: $workspaceTiers
        ));
    }
}
