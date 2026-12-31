<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\LineItems\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 1051,
    'name' => 'line_items',
    'label' => 'Line Items Settings',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->coreTable('line_item_field_records'),
    'table_alias' => 'li',
    'route_url' => '/settings/modules/line-items/line-item-fields',
    'api_endpoint' => '/api/v1/line-items/items',
    'icon_class' => 'bi bi-boxes',
    'description' => 'Document line items, dynamic columns and pricing configuration',
    'tier' => 'workspace',
    'pack' => 'Start',
    'allowed_profiles' => ['workspace'],
    'default_view' => 'list',
    'has_list' => 1,
    'has_grid' => 0,
    'assets' => [
        'disable_engine_create' => true,
        'workload_only'         => true,
        'also_when_modules'     => [
            'invoices', 'goods_receipts', 'goods_issues', 'internal_receipts',
            'internal_issues', 'warehouse_returns', 'warehouse_transfers_out', 'warehouse_transfers_in',
        ],
        'also_when_capability'  => 'sales',
        'shell_scripts'         => [
            '/assets/modules/line-items/line-items-sortable.js',
            '/assets/modules/line-items/line-items-fullscreen.js',
            '/assets/modules/line-items/line-items-currency.js',
            '/assets/modules/line-items/line-items-formatting.js',
            '/assets/modules/line-items/line-items-catalog-apply.js',
            '/assets/modules/line-items/line-items-catalog-modal.js',
            '/assets/modules/line-items/line-items-catalog-suggest.js',
            '/assets/modules/line-items/line-items-quick-ops.js',
            '/assets/modules/line-items/line-items-items.js',
        ],
    ],
    'menu' => null,
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access line items settings module',
        'edit' => 'Configure line item columns and tax calculation',
    ],
    'settings' => [],
    'cron' => [],
];
