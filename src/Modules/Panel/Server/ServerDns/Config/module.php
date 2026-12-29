<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'server_dns',
    'is_configuration' => true,
    'label' => 'DNS Servers',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('server_dns'),
    'table_alias' => 'dns',
    'route_url' => '/server/dns',
    'api_endpoint' => '/api/v1/engine/server_dns/list',
    'icon_class' => 'bi bi-globe2',
    'description' => 'Domain Name System name resolution servers catalog',
    'id' => 1246,
    'tier' => 'panel',
    'pack' => 'Server',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-server',
        'sort_order' => 50,
        'label' => 'DNS Servers',
        'icon' => 'bi bi-globe2',
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access DNS servers',
        'create' => 'Create DNS server',
        'edit' => 'Edit DNS server',
        'delete' => 'Delete DNS server',
    ],
    'settings' => [],
    'cron' => [],
];
