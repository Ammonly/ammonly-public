<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 67,
    'name' => 'emails',
    'label' => 'Emails',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('emails'),
    'table_alias' => 'eml',
    'route_url' => '/emails',
    'api_endpoint' => '/api/v1/engine/emails/list',
    'icon_class' => 'bi bi-envelope-at',
    'tier' => 'workspace',
    'pack' => 'Desk',
    'allowed_profiles' => ['workspace'],
    'profiles' => ['workspace'],
    'menu' => [
        'parent' => 'tools',
        'parent_label' => 'Tools',
        'parent_icon' => 'bi bi-tools',
        'sort_order' => 50,
        'label' => 'Emails',
        'icon' => 'bi bi-envelope-at',
    ],
    'dependencies' => ['user_mailboxes'],
    'permissions' => array (
      'access' => 'Access emails module',
      'create' => 'Create email message',
      'edit' => 'Edit email message',
      'delete' => 'Delete email message',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
