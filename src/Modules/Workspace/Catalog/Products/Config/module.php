<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'products',
    'label' => 'Products',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('products'),
    'table_alias' => 'prd',
    'route_url' => '/products',
    'api_endpoint' => '/api/v1/engine/products/list',
    'icon_class' => 'bi bi-box-seam',
    'description' => 'Product and merchandise catalog management module',
    'tier' => 'workspace',
    'pack' => 'Catalog',
    'allowed_profiles' => ['workspace'],
    'assets' => [
        'supports_purchase_order_reorder' => true,
        'grid_scripts' => ['/assets/engine/logistics/catalog-reorder-modal.js'],
    ],
    'prefix' => array (
      'code' => 'PRD',
      'field_key' => 'product_name',
      'pattern' => 'PRD/{YYYY}/{NR}',
      'leading_zeros' => 5,
    ),
    'menu' => [
        'parent' => 'catalog',
        'parent_label' => 'Products & Services',
        'parent_icon' => 'bi bi-box-seam',
        'sort_order' => 10,
        'label' => 'Products',
        'icon' => 'bi bi-box-seam',
    ],
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access products module',
      'create' => 'Create new product',
      'edit' => 'Edit existing product',
      'delete' => 'Delete product',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
