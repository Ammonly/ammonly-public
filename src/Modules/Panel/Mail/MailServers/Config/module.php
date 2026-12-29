<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'mail_servers',
    'is_configuration' => true,
    'label' => 'Mail Servers',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('mail_servers'),
    'table_alias' => 'msrv',
    'route_url' => '/mail/servers',
    'api_endpoint' => '/api/v1/engine/mail_servers/list',
    'icon_class' => 'bi bi-hdd-network',
    'description' => 'Management of IMAP, POP3, and SMTP email infrastructure',
    'id' => 53,
    'tier' => 'panel',
    'pack' => 'Mail',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-envelope-gear',
        'sort_order' => 10,
        'label' => 'Mail Servers',
        'icon' => 'bi bi-hdd-network',
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access mail servers',
        'create' => 'Create mail server',
        'edit' => 'Edit mail server',
        'delete' => 'Delete mail server',
    ],
    'settings' => [],
    'cron' => [],
];
