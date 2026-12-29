<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$icon = 'bi bi-file-earmark-check';

return [
    'id' => 51,
    'name' => 'contracts',
    'label' => 'Contracts',
    'type' => 'crud',
    'archetype' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('contracts'),
    'table_alias' => 'ctr',
    'route_url' => '/contracts',
    'api_endpoint' => '/api/v1/engine/contracts/list',
    'icon_class' => $icon,
    'description' => 'Service contract, flat-rate package, and SLA management module',
    'tier' => 'workspace',
    'pack' => 'Support',
    'allowed_profiles' => ['workspace'],
    'prefix' => array (
      'code' => 'SLA',
      'field_key' => 'contract_no',
      'pattern' => 'SLA/{YYYY}/{NR}',
      'leading_zeros' => 5,
    ),
    'menu' => [
        'parent' => 'sales',
        'parent_label' => 'Sales',
        'parent_icon' => 'bi bi-graph-up',
        'sort_order' => 30,
        'label' => 'Contracts',
        'icon' => $icon,
    ],
    'dependencies' => array (
      0 => 'companies',
    ),
    'permissions' => array (
      'access' => 'Access contracts module',
      'create' => 'Create new contract',
      'edit' => 'Edit existing contract',
      'delete' => 'Delete contract',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
