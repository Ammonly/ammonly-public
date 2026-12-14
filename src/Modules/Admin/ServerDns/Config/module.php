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
    'allowed_profiles' => ['panel'],
    'fields' => [
        'id' => [
            'label' => 'ID',
            'uitype' => 2001,
            'is_system' => true,
            'is_readonly' => true,
            'sort_order' => 10,
        ],
        'name' => [
            'label' => 'Server Name',
            'uitype' => 1001,
            'is_mandatory' => true,
            'sort_order' => 20,
        ],
        'ip_address' => [
            'label' => 'IP Address',
            'uitype' => 1001,
            'is_mandatory' => true,
            'sort_order' => 30,
        ],
        'port' => [
            'label' => 'Port',
            'uitype' => 2001,
            'default_value' => '53',
            'sort_order' => 40,
        ],
        'protocol' => [
            'label' => 'Protocol',
            'uitype' => 1001,
            'default_value' => 'UDP',
            'sort_order' => 50,
        ],
        'provider' => [
            'label' => 'Provider',
            'uitype' => 1001,
            'sort_order' => 60,
        ],
        'is_default' => [
            'label' => 'Default',
            'uitype' => 5001,
            'default_value' => '0',
            'sort_order' => 70,
        ],
        'status' => [
            'label' => 'Status',
            'uitype' => 1001,
            'default_value' => 'online',
            'sort_order' => 80,
        ],
        'special_access' => [
            'label' => 'Status Access',
            'uitype' => 6010,
            'picklist_id' => 80,
            'default_value' => '1',
            'sort_order' => 90,
        ],
    ],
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
