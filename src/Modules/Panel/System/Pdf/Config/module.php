<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'pdf_templates',
    'is_configuration' => true,
    'label' => 'PDF Templates',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('pdf_template'),
    'table_alias' => 'ptpl',
    'route_url' => '/pdf-templates',
    'api_endpoint' => '/api/v1/engine/pdf_templates/list',
    'icon_class' => 'bi bi-file-earmark-pdf',
    'description' => 'Modern PDF template designer and document generation engine',
    'tier' => 'panel',
    'pack' => 'System',
    'is_panel_managed' => true,
    'default_view' => 'tree',
    'has_list' => true,
    'has_grid' => false,
    'has_tree' => true,
    'allowed_profiles' => \App\Core\Tier\Domain\Service\TierRegistry::names(),
    'menu' => [
        'parent' => 'settings',
        'parent_label' => 'Settings',
        'parent_icon' => 'bi bi-sliders',
        'sort_order' => 50,
        'label' => 'PDF Templates',
        'icon' => 'bi bi-file-earmark-pdf',
    ],
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access PDF templates',
      'create' => 'Create PDF template',
      'edit' => 'Edit PDF template',
      'delete' => 'Delete PDF template',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
