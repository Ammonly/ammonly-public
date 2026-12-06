<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'currencies',
    'is_configuration' => true,
    'label' => 'Currencies',
    'type' => 'dynamic',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('currencies'),
    'table_alias' => 'curr',
    'route_url' => '/settings/currencies',
    'api_endpoint' => '/api/v1/currencies',
    'icon_class' => 'bi bi-currency-exchange',
    'description' => 'Currencies, exchange rates and daily currency tables',
    'tier' => 'panel',
    'allowed_profiles' => [
        'panel',
        'helpdesk',
        'crm',
    ],
    'menu' => [
        'parent' => 'settings',
        'parent_label' => 'Settings',
        'parent_icon' => 'bi bi-gear',
        'sort_order' => 30,
        'label' => 'Currencies',
        'icon' => 'bi bi-currency-exchange',
    ],
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access currencies',
      'create' => 'Create currency',
      'edit' => 'Edit currency',
      'delete' => 'Delete currency',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
