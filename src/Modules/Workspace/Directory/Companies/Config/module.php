<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'companies',
    'label' => 'Companies',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('companies'),
    'table_alias' => 'cmp',
    'route_url' => '/companies',
    'api_endpoint' => '/api/v1/engine/companies/list',
    'icon_class' => 'bi bi-building',
    'description' => 'Company and customer data management module',
    'tier' => 'workspace',
    'pack' => 'Directory',
    'allowed_profiles' => ['workspace'],
    'prefix' => array (
      'code' => 'CMP',
      'field_key' => 'name',
      'pattern' => 'CMP/{YYYY}/{NR}',
      'leading_zeros' => 5,
    ),
    'menu' => [
        'parent' => 'crm',
        'parent_label' => 'CRM',
        'parent_icon' => 'bi bi-people',
        'sort_order' => 10,
        'label' => 'Companies',
        'icon' => 'bi bi-building',
    ],
    'dependencies' => ['contacts'],
    'permissions' => array (
      'access' => 'Access companies module',
      'create' => 'Create new company',
      'edit' => 'Edit existing company',
      'delete' => 'Delete company',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
