<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'quotes',
    'label' => 'Quotes',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('crm')->moduleTable('quotes'),
    'table_alias' => 'quo',
    'route_url' => '/quotes',
    'api_endpoint' => '/api/v1/engine/quotes/list',
    'icon_class' => 'bi bi-file-earmark-text',
    'description' => 'Sales quotes and commercial proposals management module',
    'tier' => 'crm',
    'allowed_profiles' => array(0 => 'crm'),
    'prefix' => array (
      'code' => 'OF',
      'field_key' => 'quote_number',
      'pattern' => 'OF/{YYYY}/{NR}',
      'leading_zeros' => 4,
    ),
    'menu' => [
        'parent' => 'sales',
        'parent_label' => 'Sales',
        'parent_icon' => 'bi bi-graph-up',
        'sort_order' => 20,
        'label' => 'Quotes',
        'icon' => 'bi bi-file-earmark-text',
    ],
    'dependencies' => array (
      0 => 'companies',
      1 => 'opportunities',
    ),
    'permissions' => array (
      'access' => 'Access quotes module',
      'create' => 'Create new quote',
      'edit' => 'Edit existing quote',
      'delete' => 'Delete quote',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
