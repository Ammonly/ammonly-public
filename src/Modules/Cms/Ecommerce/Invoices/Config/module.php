<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$cmsInvoicesIcon = 'bi bi-receipt-cutoff';

return [
    'id'               => 141,
    'name'             => 'cms_invoices',
    'label'            => 'Invoices',
    'type'             => 'crud',
    'version'          => '1.0.0',
    'is_active'        => 0,
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('cms')->moduleTable('invoices'),
    'table_alias'      => 'sinv',
    'route_url'        => '/cms/account/invoices',
    'api_endpoint'     => '/api/v1/engine/cms_invoices/list',
    'icon_class'       => $cmsInvoicesIcon,
    'description'      => 'CMS customer account invoices and visualizations (disabled by default)',
    'tier'             => 'cms',
    'pack'             => 'Ecommerce',
    'allowed_profiles' => ['cms'],
    'menu'             => [
        'parent'       => 'cms_sales_group',
        'parent_label' => 'Sales',
        'parent_icon'  => 'bi bi-bag-check',
        'sort_order'   => 3,
        'label'        => 'Invoices',
        'icon'         => $cmsInvoicesIcon,
    ],
    'has_list'         => 1,
    'has_grid'         => 1,
    'default_view'     => 'list',
];
