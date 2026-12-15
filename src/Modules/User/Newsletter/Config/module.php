<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 95,
    'name' => 'newsletter',
    'label' => 'Newsletter',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('crm')->moduleTable('newsletter'),
    'table_alias' => 'nwl',
    'route_url' => '/newsletter',
    'api_endpoint' => '/api/v1/engine/newsletter/list',
    'icon_class' => 'bi bi-envelope-paper',
    'description' => 'CRM marketing newsletter event ledger linked to Contacts and Campaigns',
    'tier' => 'crm',
    'system_key' => 'crm.newsletter',
    'allowed_profiles' => ['crm'],
    'menu' => [
        'parent' => 'marketing',
        'parent_label' => 'Marketing',
        'parent_icon' => 'bi bi-megaphone',
        'label' => 'Newsletter',
        'icon' => 'bi bi-envelope-paper',
        'sort_order' => 30,
    ],
    'dependencies' => ['contacts', 'campaigns'],
    'permissions' => [
        'access' => 'Access newsletter module',
        'create' => 'Create newsletter event',
        'edit' => 'Edit newsletter event',
        'delete' => 'Delete newsletter event',
    ],
    'settings' => [],
    'cron' => [],
];
