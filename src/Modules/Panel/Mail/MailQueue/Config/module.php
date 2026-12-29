<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'mail_queue',
    'is_configuration' => true,
    'label' => 'Email Queue',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('mail_queue'),
    'table_alias' => 'mq',
    'route_url' => '/mail/queue',
    'api_endpoint' => '/api/v1/engine/mail_queue/list',
    'icon_class' => 'bi bi-envelope-paper',
    'description' => 'Outgoing email dispatch queue and delivery audit logs',
    'id' => 23,
    'tier' => 'panel',
    'pack' => 'Mail',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-envelope-gear',
        'sort_order' => 40,
        'label' => 'Email Queue',
        'icon' => 'bi bi-envelope-paper',
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access email queue',
        'delete' => 'Delete queue items',
    ],
    'settings' => [],
    'cron' => [],
];
