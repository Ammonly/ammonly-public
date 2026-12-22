<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative pre-DB bootstrap module asset map (styles, scripts, tree labels).
 *
 * @return array<string, array<string, mixed>>
 */
$leafletCss = '/assets/vendor/leaflet/leaflet.css';
$leafletJs = '/assets/vendor/leaflet/leaflet.js';
$structureTreeJs = [
    '/assets/vendor/echarts/echarts.min.js',
    '/assets/modules/structure/structure-hierarchy-tree.js',
];
$adminSecCss = '/assets/modules/admin/administrator-security-tabs.css';
$adminSecJs = '/assets/modules/admin/administrator-security-tabs.js';
$builderStyles = [
    '/assets/engine/module-builder/module-builder-stepper.css',
    '/assets/engine/module-builder/module-builder-tiles.css',
];
$fieldWizardJs = [
    '/assets/engine/module-fields/field-wizard-catalog.js',
    '/assets/engine/module-fields/field-wizard-picklist.js',
    '/assets/engine/module-fields/field-wizard-data.js',
    '/assets/engine/module-fields/field-wizard-modal.js',
];
$moduleCatalogDetailJs = array_merge(['/assets/engine/icons-catalog.js'], $fieldWizardJs, [
    '/assets/engine/module-builder/module-wizard-catalog.js',
    '/assets/engine/module-builder/module-wizard-structure.js',
    '/assets/engine/module-builder/module-wizard-modal.js',
    '/assets/engine/module-fields/module-fields-delete.js',
    '/assets/engine/module-fields/module-fields-composite.js',
    '/assets/engine/module-fields/module-fields-modal.js',
    '/assets/engine/module-fields/module-fields-row.js',
    '/assets/engine/module-fields/module-fields-table.js',
    '/assets/engine/module-fields.js',
    '/assets/engine/relations/module-relations-filters.js',
    '/assets/engine/relations/module-relations-picklists.js',
    '/assets/engine/module-relations.js',
]);
$picklistDetailJs = [
    '/assets/engine/icons-catalog.js',
    '/assets/engine/picklist/picklist-icon-picker.js',
    '/assets/engine/picklist/picklist-modal.js',
    '/assets/engine/record/picklist-stage-metadata.js',
    '/assets/engine/picklist/picklist-table.js',
    '/assets/engine/picklist-values.js',
];

return [
    'settings_parameters' => [
        'tree_label'  => 'Configuration',
        'tree_icon'   => 'bi bi-sliders2',
        'grid_styles' => ['/assets/modules/settings/settings-configuration.css'],
    ],
    'system_structure' => [
        'tree_label'               => 'Hierarchy',
        'tree_icon'                => 'bi bi-diagram-3',
        'supports_hierarchy_modal' => true,
        'tree_scripts'             => $structureTreeJs,
        'detail_styles'            => [
            $leafletCss,
            '/assets/modules/structure/structure-map.css',
        ],
        'detail_scripts'           => [
            $leafletJs,
            '/assets/modules/structure/structure-map.js',
        ],
        'edit_styles'              => [$leafletCss],
    ],
    'structure' => [
        'tree_label'               => 'Hierarchy',
        'tree_icon'                => 'bi bi-diagram-3',
        'supports_hierarchy_modal' => true,
        'tree_scripts'             => $structureTreeJs,
        'detail_styles'            => [
            $leafletCss,
            '/assets/modules/structure/structure-map.css',
        ],
        'detail_scripts'           => [
            $leafletJs,
            '/assets/modules/structure/structure-map.js',
        ],
        'edit_styles'              => [$leafletCss],
    ],
    'sync_profiles' => [
        'tree_label' => 'Wizard',
        'tree_icon'  => 'bi bi-magic',
    ],
    'emails' => [
        'supports_email_preview' => true,
        'detail_styles'          => ['/assets/css/email-preview.css'],
        'detail_scripts'         => ['/assets/engine/mail/email-viewer-preview.js'],
    ],
    'webmail' => [
        'supports_email_preview' => true,
        'detail_styles'          => ['/assets/css/email-preview.css'],
        'detail_scripts'         => ['/assets/engine/mail/email-viewer-preview.js'],
    ],
    'projects' => [
        'detail_styles'  => ['/assets/engine/gantt/ammonly-gantt.css'],
        'detail_scripts' => [
            '/assets/engine/gantt/ammonly-gantt-renderers.js',
            '/assets/engine/gantt/ammonly-gantt.js',
        ],
    ],
    'project_stages' => [
        'detail_styles'  => ['/assets/engine/gantt/ammonly-gantt.css'],
        'detail_scripts' => [
            '/assets/engine/gantt/ammonly-gantt-renderers.js',
            '/assets/engine/gantt/ammonly-gantt.js',
        ],
    ],
    'users' => [
        'has_cards'      => true,
        'cards_config'   => [
            'avatar_field'       => 'avatar_url',
            'title_fields'       => ['first_name', 'last_name'],
            'subtitle_field'     => 'job_title',
            'badge_field'        => 'status',
            'body_fields'        => ['email', 'phone', 'username', 'locale', 'timezone'],
            'density'            => 'standard',
            'show_labels'        => false,
            'hide_empty'         => true,
            'show_quick_actions' => true,
        ],
        'detail_styles'  => [$leafletCss, $adminSecCss],
        'detail_scripts' => [$leafletJs, $adminSecJs],
        'edit_styles'    => [$leafletCss, $adminSecCss],
        'edit_scripts'   => [$leafletJs, $adminSecJs],
    ],
    'system_users' => [
        'has_cards'      => true,
        'cards_config'   => [
            'avatar_field'       => 'avatar_url',
            'title_fields'       => ['first_name', 'last_name'],
            'subtitle_field'     => 'job_title',
            'badge_field'        => 'status',
            'body_fields'        => ['email', 'phone', 'username', 'locale', 'timezone'],
            'density'            => 'standard',
            'show_labels'        => false,
            'hide_empty'         => true,
            'show_quick_actions' => true,
        ],
        'detail_styles'  => [$leafletCss, $adminSecCss],
        'detail_scripts' => [$leafletJs, $adminSecJs],
        'edit_styles'    => [$leafletCss, $adminSecCss],
        'edit_scripts'   => [$leafletJs, $adminSecJs],
    ],
    'contacts' => [
        'has_cards'    => true,
        'cards_config' => [
            'avatar_field'       => null,
            'title_fields'       => ['first_name', 'last_name'],
            'subtitle_field'     => 'job_title',
            'badge_field'        => 'helpdesk_role',
            'body_fields'        => ['organizations', 'email', 'phone', 'address_city', 'tags', 'owner'],
            'density'            => 'standard',
            'show_labels'        => false,
            'hide_empty'         => true,
            'show_quick_actions' => true,
        ],
    ],
    'shop_contacts' => [
        'disable_engine_create' => true,
        'has_cards'             => true,
        'cards_config'          => [
            'avatar_field'       => null,
            'title_fields'       => ['first_name', 'last_name'],
            'subtitle_field'     => 'job_title',
            'badge_field'        => 'status',
            'body_fields'        => ['email', 'phone', 'address_city'],
            'density'            => 'standard',
            'show_labels'        => false,
            'hide_empty'         => true,
            'show_quick_actions' => true,
        ],
    ],
    'pdf_templates' => [
        'create_full_width'    => true,
        'template_engine_kind' => 'pdf',
        'builder_url_prefix'   => '/pdf/templates/builder/',
    ],
    'mail_templates' => [
        'create_full_width'    => true,
        'template_engine_kind' => 'mail',
        'builder_url_prefix'   => '/mail/templates/builder/',
    ],
    'system_fields' => [
        'wizard_edit_class' => 'btn-edit-field-wizard',
        'wizard_edit_label' => 'Edit field (Wizard)',
        'detail_styles'     => $builderStyles,
        'detail_scripts'    => $fieldWizardJs,
    ],
    'system_modules' => [
        'wizard_edit_class' => 'btn-edit-module-wizard',
        'wizard_edit_label' => 'Edit module (Wizard)',
        'detail_styles'     => $builderStyles,
        'detail_scripts'    => $moduleCatalogDetailJs,
    ],
    'modules' => [
        'wizard_edit_class' => 'btn-edit-module-wizard',
        'wizard_edit_label' => 'Edit module (Wizard)',
        'detail_styles'     => $builderStyles,
        'detail_scripts'    => $moduleCatalogDetailJs,
    ],
    'workflows'        => ['configuration_param' => 'workflow_id'],
    'user_mailboxes'   => ['supports_instance_banner' => true],
    'system_languages' => ['supports_translations_widget' => true],
    'automation_cron'  => ['supports_cron_activity' => true],
    'cron'             => ['supports_cron_activity' => true],
    'calendar'         => ['default_sections_layout' => 'accordion'],
    'tickets'          => ['supports_kb_publish' => true],
    'system_picklists' => [
        'tree_scripts'   => [
            '/assets/engine/picklist/picklist-icon-picker.js',
            '/assets/engine/picklist/picklist-modal.js',
            '/assets/engine/record/picklist-stage-metadata.js',
            '/assets/engine/picklist/picklist-table.js',
            '/assets/modules/picklists/picklists-manager.js',
        ],
        'detail_scripts' => $picklistDetailJs,
    ],
    'picklists'   => ['detail_scripts' => $picklistDetailJs],
    'system_tags' => ['detail_scripts' => ['/assets/engine/tags/tag-values-manager.js']],
    'tags'        => ['detail_scripts' => ['/assets/engine/tags/tag-values-manager.js']],
    'layout_widgets' => [
        'create_scripts' => ['/assets/engine/record/layout-widget-position-helper.js'],
        'edit_scripts'   => ['/assets/engine/record/layout-widget-position-helper.js'],
    ],
    'view_templates' => [
        'grid_scripts' => ['/assets/engine/record/template-import-modal.js'],
    ],
    'invoices' => [
        'supports_ksef_sync'    => true,
        'supports_ksef_qr_scan' => true,
        'ksef_inbound_sync'     => false,
        'grid_scripts'          => ['/assets/engine/ksef/ksef-modals.js'],
        'detail_scripts'        => ['/assets/engine/ksef/ksef-modals.js'],
    ],
    'cost_invoices' => [
        'supports_ksef_sync'    => true,
        'supports_ksef_qr_scan' => true,
        'ksef_inbound_sync'     => true,
        'grid_scripts'          => ['/assets/engine/ksef/ksef-modals.js'],
        'detail_scripts'        => ['/assets/engine/ksef/ksef-modals.js'],
    ],
    'invoice_payments' => [
        'detail_scripts' => ['/assets/engine/accounting/payment-line-settlement.js'],
    ],
    'automation_queue' => ['disable_engine_create' => true],
    'data_mapping'     => ['disable_engine_create' => true],
    'server_instances' => ['disable_engine_create' => true],
    'dav'              => ['disable_engine_create' => true],
    'inventory'        => ['disable_engine_create' => true],
    'shop_companies'   => ['disable_engine_create' => true],
    'shop_orders'      => ['disable_engine_create' => true],
    'shop_inquiries'   => ['disable_engine_create' => true],
    'shop_tickets'     => ['disable_engine_create' => true],
];
