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
    'description' => 'Multi-channel newsletter subscribers, category preferences, and consent registry',
    'tier' => 'crm',
    'allowed_profiles' => ['crm'],
    'menu' => [
        'parent' => 'marketing',
        'parent_label' => 'Marketing',
        'parent_icon' => 'bi bi-megaphone',
        'label' => 'Newsletter',
        'icon' => 'bi bi-envelope-paper',
        'sort_order' => 10,
    ],
    'dependencies' => ['contacts', 'companies', 'partners'],
    'permissions' => [
        'access' => 'Access newsletter module',
        'create' => 'Create newsletter subscriber',
        'edit' => 'Edit newsletter subscriber',
        'delete' => 'Delete newsletter subscriber',
    ],
    'settings' => [],
    'cron' => [],
];
