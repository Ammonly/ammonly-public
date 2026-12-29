<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 58,
    'name' => 'mail_reputation',
    'label' => 'Mail Reputation',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('mail_reputation'),
    'table_alias' => 'mrep',
    'route_url' => '/mail/reputation',
    'api_endpoint' => '/api/v1/engine/mail_reputation/list',
    'icon_class' => 'bi bi-shield-check',
    'description' => 'Domain and IP email reputation, trusted senders, RBL/CERT.pl telemetry, and admin overrides',
    'tier' => 'panel',
    'pack' => 'Mail',
    'is_panel_managed' => true,
    'is_configuration' => true,
    'allowed_profiles' => ['all'],
    'menu' => [
        'parent' => 'group_mail',
        'parent_label' => 'Mail',
        'parent_icon' => 'bi bi-envelope',
        'sort_order' => 45,
        'label' => 'Mail Reputation',
        'icon' => 'bi bi-shield-check',
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access mail reputation registry',
        'create' => 'Create mail reputation rule',
        'edit' => 'Edit mail reputation rule and override status',
        'delete' => 'Archive or delete mail reputation rule',
    ],
    'settings' => [],
    'cron' => [],
];
