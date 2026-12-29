<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'mail_smtp',
    'is_configuration' => true,
    'label' => 'SMTP Servers',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('mail_smtp'),
    'table_alias' => 'ms',
    'route_url' => '/mail/smtp',
    'api_endpoint' => '/api/v1/engine/mail_smtp/list',
    'icon_class' => 'bi bi-server',
    'description' => 'Outgoing SMTP mail servers configuration and health testing',
    'id' => 21,
    'tier' => 'panel',
    'pack' => 'Mail',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-envelope-gear',
        'sort_order' => 30,
        'label' => 'SMTP Servers',
        'icon' => 'bi bi-server',
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access SMTP servers',
        'create' => 'Create SMTP server',
        'edit' => 'Edit SMTP server',
        'delete' => 'Delete SMTP server',
    ],
    'settings' => [],
    'cron' => [],
];
