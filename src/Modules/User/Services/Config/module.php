<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'services',
    'label' => 'Services',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('crm')->moduleTable('services'),
    'table_alias' => 'srv',
    'route_url' => '/services',
    'api_endpoint' => '/api/v1/engine/services/list',
    'icon_class' => 'bi bi-gear-wide-connected',
    'description' => 'Professional service catalog and rate cards',
    'tier' => 'crm',
    'allowed_profiles' => ['crm'],
    'menu' => [
        'parent' => 'catalog',
        'parent_label' => 'Products & Services',
        'parent_icon' => 'bi bi-box-seam',
        'label' => 'Services',
        'icon' => 'bi bi-gear-wide-connected',
        'sort_order' => 20,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access services module',
        'create' => 'Create services record',
        'edit' => 'Edit services record',
        'delete' => 'Delete services record',
    ],
    'settings' => [],
    'cron' => [],
];
