<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$icon = 'bi bi-people';

return [
    'id' => 40,
    'name' => 'partners',
    'label' => 'Partners',
    'type' => 'crud',
    'archetype' => 'crud',
    'reference' => 'companies',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('partners'),
    'table_alias' => 'ptn',
    'route_url' => '/partners',
    'api_endpoint' => '/api/v1/engine/partners/list',
    'icon_class' => $icon,
    'description' => 'Business partners and cooperation management module',
    'tier' => 'workspace',
    'pack' => 'Directory',
    'allowed_profiles' => ['workspace'],
    'prefix' => array (
      'code' => 'PTN',
      'field_key' => 'name',
      'pattern' => 'PTN/{YYYY}/{NR}',
      'leading_zeros' => 5,
    ),
    'menu' => [
        'parent' => 'crm',
        'parent_label' => 'CRM',
        'parent_icon' => $icon,
        'sort_order' => 30,
        'label' => 'Partners',
        'icon' => $icon,
    ],
    'dependencies' => ['contacts'],
    'permissions' => array (
      'access' => 'Access partners module',
      'create' => 'Create new partner',
      'edit' => 'Edit existing partner',
      'delete' => 'Delete partner',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
