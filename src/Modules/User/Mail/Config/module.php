<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'emails',
    'label' => 'Emails',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => 'c_mod_emails_records',
    'table_alias' => 'eml',
    'route_url' => '/emails',
    'api_endpoint' => '/htmx/engine/emails/list',
    'icon_class' => 'bi bi-envelope-at',
    'tier' => 'crm',
    'allowed_profiles' => array(0 => 'crm'),
    'profiles' => array (
      0 => 'crm',
    ),
    'menu' => [
        'parent' => 'virtual_desk',
        'parent_label' => 'Virtual Desk',
        'parent_icon' => 'bi bi-laptop',
        'sort_order' => 5,
        'label' => 'Emails',
        'icon' => 'bi bi-envelope-at',
    ],
    'dependencies' => array (
    ),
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
