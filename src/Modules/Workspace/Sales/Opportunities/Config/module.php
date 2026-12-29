<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'opportunities',
    'label' => 'Opportunities',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('opportunities'),
    'table_alias' => 'opp',
    'route_url' => '/opportunities',
    'api_endpoint' => '/api/v1/engine/opportunities/list',
    'icon_class' => 'bi bi-bullseye',
    'description' => 'Sales opportunities and deal pipeline management module',
    'tier' => 'workspace',
    'pack' => 'Sales',
    'allowed_profiles' => ['workspace'],
    'prefix' => array (
      'code' => 'SZ',
      'field_key' => 'opportunity_number',
      'pattern' => 'SZ/{YYYY}/{NR}',
      'leading_zeros' => 4,
    ),
    'menu' => [
        'parent' => 'sales',
        'parent_label' => 'Sales',
        'parent_icon' => 'bi bi-graph-up',
        'sort_order' => 10,
        'label' => 'Opportunities',
        'icon' => 'bi bi-bullseye',
    ],
    'dependencies' => array (
      0 => 'companies',
      1 => 'partners',
      2 => 'contacts',
    ),
    'permissions' => array (
      'access' => 'Access opportunities module',
      'create' => 'Create new opportunity',
      'edit' => 'Edit existing opportunity',
      'delete' => 'Delete opportunity',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
