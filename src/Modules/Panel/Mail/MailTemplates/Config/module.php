<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'mail_templates',
    'is_configuration' => true,
    'label' => 'Email Templates',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('mail_template'),
    'table_alias' => 'mt',
    'route_url' => '/mail/templates',
    'api_endpoint' => '/api/v1/engine/mail_templates/list',
    'icon_class' => 'bi bi-file-earmark-richtext',
    'description' => 'WYSIWYG email templates and notifications',
    'id' => 22,
    'tier' => 'panel',
    'pack' => 'Mail',
    'is_panel_managed' => true,
    'default_view' => 'tree',
    'has_list' => true,
    'has_grid' => false,
    'has_tree' => true,
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-envelope-gear',
        'label' => 'Email Templates',
        'icon' => 'bi bi-file-earmark-richtext',
        'sort_order' => 35,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access mail_templates module',
        'create' => 'Create mail_templates record',
        'edit' => 'Edit mail_templates record',
        'delete' => 'Delete mail_templates record',
    ],
    'settings' => [],
    'cron' => [],
];
