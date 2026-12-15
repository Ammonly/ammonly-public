-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Declarative Module Capabilities, Assets & Field Title Flags (Panel Tier 1)
-- ============================================================================

UPDATE `p_core_module_records`
SET `is_control_plane_only` = 1,
    `is_panel_managed` = 0
WHERE `name` IN (
    'server_instances', 'sso_providers', 'sync_monitor', 'sync_profiles',
    'system_api', 'system_debugging', 'system_updates', 'system_record_views', 'system_sharing'
);

UPDATE `p_core_module_records`
SET `is_control_plane_only` = 0
WHERE `name` IN (
    'account_lockouts', 'automation_cron', 'automation_queue',
    'logs_api', 'logs_cron', 'mail_queue', 'mail_servers', 'mail_smtp',
    'user_password_resets', 'workflows'
);

UPDATE `p_core_module_records`
SET `is_configuration` = 1
WHERE `name` IN (
    'about_libraries', 'about_licenses', 'about_requirements',
    'access', 'account_lockouts', 'actions', 'automation_cron', 'automation_queue',
    'checklist', 'cron', 'currencies', 'data_mapping', 'discounts', 'fields', 'filters',
    'impersonation', 'instances', 'integrations', 'ksef_sync_logs', 'layout_widgets',
    'logs_ai_chat', 'logs_api', 'logs_audit_actions', 'logs_audit_create', 'logs_audit_delete',
    'logs_audit_guest', 'logs_audit_read', 'logs_audit_update', 'logs_auth', 'logs_cron', 'logs_sessions',
    'mail_queue', 'mail_reputation', 'mail_reputation_events', 'mail_servers', 'mail_smtp', 'mail_templates',
    'menu', 'modules',
    'pdf_templates', 'picklists', 'prefixes', 'profiles', 'queue',
    'relations_1m', 'relations_grid', 'relations_mm', 'sections',
    'server_dns', 'server_instances', 'settings', 'settings_parameters',
    'shop_payment_methods', 'shop_shipping_methods', 'sso_providers', 'structure',
    'sync_monitor', 'sync_profiles',
    'system_access', 'system_actions', 'system_api', 'system_debugging', 'system_fields',
    'system_filters', 'system_languages', 'system_menu', 'system_modules', 'system_picklists',
    'system_prefixes', 'system_profiles', 'system_record_views', 'system_relations_1m',
    'system_relations_grid', 'system_relations_mm', 'system_sections', 'system_sharing',
    'system_structure', 'system_tags', 'system_uitypes', 'system_updates', 'system_users',
    'system_view_templates', 'system_widgets', 'system_widgets_layout', 'system_widgets_record',
    'tags', 'taxes', 'uitypes', 'user_password_resets', 'users', 'view_templates',
    'widgets', 'widgets_record', 'workflows'
);

UPDATE `p_core_module_records`
SET `has_nested_set` = 1,
    `has_tree` = 1
WHERE `name` IN ('system_menu', 'categories', 'shop_categories');

UPDATE `p_core_module_records`
SET `has_email_thread` = 1
WHERE `name` IN ('tickets', 'contacts', 'companies');

UPDATE `p_core_module_records`
SET `default_create_mode` = 'standard',
    `assets_json` = CONCAT(
        '{"grid_scripts":["/assets/engine/documents/document-folders-tree-render.js",',
        '"/assets/engine/documents/document-folders-tree.js"]}'
    )
WHERE `name` = 'documents';

UPDATE `p_core_module_records`
SET `has_kanban` = 1,
    `kanban_field_name` = 'ticket_status',
    `kanban_config_json` = '{"status_col":"ticket_status","name_col":"subject","picklist_id":61}'
WHERE `name` = 'tickets';

UPDATE `p_core_module_records`
SET `has_kanban` = 1,
    `has_gantt` = 1,
    `kanban_field_name` = 'project_status',
    `kanban_config_json` = '{"status_col":"project_status","name_col":"project_name","picklist_id":110}'
WHERE `name` = 'projects';

UPDATE `p_core_module_records`
SET `has_kanban` = 1,
    `kanban_field_name` = 'stage_status',
    `kanban_config_json` = '{"status_col":"stage_status","name_col":"stage_name","picklist_id":113}'
WHERE `name` = 'project_stages';

UPDATE `p_core_module_records`
SET `has_kanban` = 1,
    `kanban_field_name` = 'task_status',
    `kanban_config_json` = '{"status_col":"task_status","name_col":"task_name","picklist_id":116}'
WHERE `name` = 'project_tasks';

UPDATE `p_core_module_records`
SET `kanban_config_json` = '{"status_col":"opportunity_status","name_col":"name","picklist_id":120}'
WHERE `name` = 'opportunities';

UPDATE `p_core_module_records`
SET `kanban_config_json` = '{"status_col":"inquiry_status","name_col":"subject"}'
WHERE `name` = 'inquiries';

UPDATE `p_core_module_records`
SET `kanban_config_json` = '{"status_col":"cart_status","name_col":"cart_number"}'
WHERE `name` = 'carts';

UPDATE `p_core_module_records`
SET `kanban_config_json` = '{"status_col":"review_status","name_col":"title","picklist_id":246}'
WHERE `name` = 'reviews';

UPDATE `p_core_module_records`
SET `calendar_config_json` = CONCAT(
    '{"title_col":"subject","start_col":"start_date","end_col":"end_date",',
    '"all_day_col":"is_all_day","supports_invite":true}'
)
WHERE `name` = 'calendar';

UPDATE `p_core_module_records`
SET `calendar_config_json` = '{"title_col":"subject","start_col":"start_time","end_col":"end_time"}'
WHERE `name` = 'work_time';

UPDATE `p_core_module_records`
SET `calendar_config_json` = '{"title_col":"project_name","start_col":"start_date","end_col":"end_date"}'
WHERE `name` = 'projects';

UPDATE `p_core_module_records`
SET `calendar_config_json` = '{"title_col":"stage_name","start_col":"start_date","end_col":"end_date"}'
WHERE `name` = 'project_stages';

UPDATE `p_core_module_records`
SET `calendar_config_json` = '{"title_col":"task_name","start_col":"start_date","end_col":"due_date"}'
WHERE `name` = 'project_tasks';

UPDATE `p_core_module_records`
SET `calendar_config_json` = '{"title_col":"subject","start_col":"created_at","end_col":"due_date"}'
WHERE `name` = 'tickets';

UPDATE `p_core_module_records`
SET `calendar_config_json` = '{"title_col":"contract_name","start_col":"start_date","end_col":"end_date"}'
WHERE `name` = 'contracts';

UPDATE `p_core_module_records`
SET `calendar_config_json` = '{"title_col":"name","start_col":"created_at","end_col":"end_date"}'
WHERE `name` = 'opportunities';

UPDATE `p_core_module_records`
SET `calendar_config_json` = '{"title_col":"subject","start_col":"issue_date","end_col":"valid_until"}'
WHERE `name` = 'quotes';

UPDATE `p_core_module_records`
SET `calendar_config_json` = '{"title_col":"order_number","start_col":"order_date","end_col":"due_date"}'
WHERE `name` IN ('orders', 'shop_orders');

UPDATE `p_core_module_records`
SET `geocoding_config_json` = CONCAT(
    '{"enabled":true,"supports_map_link":true,"supports_bulk_map":true,"supports_bulk_trip":true}'
)
WHERE `name` IN ('companies', 'partners', 'contacts', 'shop_companies', 'shop_contacts');

UPDATE `p_core_module_records`
SET `geocoding_config_json` = '{"enabled":false,"supports_bulk_map":true}'
WHERE `name` = 'logs_auth';

UPDATE `p_core_module_records`
SET `route_aliases_json` = '["/logs/password-resets"]'
WHERE `name` = 'user_password_resets';

UPDATE `p_core_module_records`
SET `route_aliases_json` = CONCAT(
    '["/users","/system/users","/panel/users","/crm/users",',
    '"/helpdesk/users","/shop/users","/shop/customers"]'
)
WHERE `name` = 'users';

UPDATE `p_core_module_records`
SET `route_aliases_json` = '["/profiles","/system/profiles"]'
WHERE `name` = 'system_profiles';

UPDATE `p_core_module_records`
SET `route_aliases_json` = '["/translations","/system/translations"]'
WHERE `name` = 'system_languages';

UPDATE `p_core_module_records`
SET `route_aliases_json` = '["/structure","/system/structure"]'
WHERE `name` = 'system_structure';

UPDATE `p_core_module_records`
SET `route_aliases_json` = '["/notifications","/system/notifications"]'
WHERE `name` = 'notifications';

UPDATE `p_core_module_records`
SET `route_aliases_json` = '["/system/plugins","/system/widgets-layout"]',
    `assets_json` = CONCAT(
        '{"detail_scripts":["/assets/engine/record/layout-widget-position-helper.js",',
        '"/assets/engine/cms/cms-studio-snippets.js",',
        '"/assets/engine/cms/cms-visual-studio.js",',
        '"/assets/engine/cms/cms-plugin-block-studio.js",',
        '"/assets/engine/cms/cms-plugin-menu-assignment.js",',
        '"/assets/engine/cms/cms-seo-and-versions-studio.js"],',
        '"create_scripts":["/assets/engine/record/layout-widget-position-helper.js",',
        '"/assets/engine/cms/cms-studio-snippets.js",',
        '"/assets/engine/cms/cms-visual-studio.js",',
        '"/assets/engine/cms/cms-plugin-block-studio.js",',
        '"/assets/engine/cms/cms-plugin-menu-assignment.js"],',
        '"edit_scripts":["/assets/engine/record/layout-widget-position-helper.js",',
        '"/assets/engine/cms/cms-studio-snippets.js",',
        '"/assets/engine/cms/cms-visual-studio.js",',
        '"/assets/engine/cms/cms-plugin-block-studio.js",',
        '"/assets/engine/cms/cms-plugin-menu-assignment.js"]}'
    )
WHERE `name` = 'layout_widgets';

UPDATE `p_core_module_records`
SET `workspace_partial` = 'engine/partials/menu_manager_board.twig',
    `assets_json` = CONCAT(
        '{"grid_styles":["/assets/modules/menu/menu-manager.css"],',
        '"tree_scripts":["/assets/engine/icons-catalog.js",',
        '"/assets/modules/menu/menu-manager-renderers.js",',
        '"/assets/modules/menu/menu-target-picker.js",',
        '"/assets/modules/menu/menu-manager.js"],',
        '"detail_scripts":["/assets/engine/cms/cms-menu-plugins-assignment.js"],',
        '"edit_scripts":["/assets/engine/cms/cms-menu-plugins-assignment.js"]}'
    )
WHERE `name` = 'system_menu';

UPDATE `p_core_module_records`
SET `workspace_partial` = 'engine/partials/profiles_manager_board.twig',
    `assets_json` = CONCAT(
        '{"grid_styles":["/assets/modules/profiles/profiles-manager.css"],',
        '"tree_scripts":["/assets/modules/profiles/profiles-manager-renderers.js",',
        '"/assets/modules/profiles/profiles-manager.js"],',
        '"create_styles":["/assets/profile/profile-matrix.css","/assets/profile/profile-switch.css"],',
        '"create_scripts":["/assets/profile/profile-matrix.js"]}'
    )
WHERE `name` = 'system_profiles';

UPDATE `p_core_module_records`
SET `workspace_partial` = 'engine/partials/access_manager_board.twig',
    `assets_json` = CONCAT(
        '{"tree_scripts":["/assets/access/access-rules-pagination.js",',
        '"/assets/access/access-rules-modal.js",',
        '"/assets/modules/access/access-manager-renderers.js",',
        '"/assets/modules/access/access-manager.js"]}'
    )
WHERE `name` = 'system_access';

UPDATE `p_core_module_records`
SET `workspace_partial` = 'engine/partials/system_api_manager_board.twig',
    `assets_json` = CONCAT(
        '{"tree_scripts":["/assets/modules/system-api/system-api-manager-renderers.js",',
        '"/assets/modules/system-api/system-api-manager.js"]}'
    )
WHERE `name` = 'system_api';

UPDATE `p_core_module_records`
SET `workspace_partial` = 'engine/partials/modules_manager_board.twig',
    `assets_json` = CONCAT(
        '{"wizard_edit_class":"btn-edit-module-wizard",',
        '"wizard_edit_label":"Edit module (Wizard)",',
        '"grid_styles":["/assets/engine/module-builder/module-builder-stepper.css",',
        '"/assets/engine/module-builder/module-builder-tiles.css",',
        '"/assets/engine/module-builder/module-builder.css"],',
        '"grid_scripts":["/assets/engine/module-builder/module-wizard-catalog.js",',
        '"/assets/engine/module-builder/module-wizard-structure.js",',
        '"/assets/engine/module-builder/module-wizard-modal.js"],',
        '"tree_scripts":["/assets/engine/module-builder/module-builder-state.js",',
        '"/assets/engine/module-builder/module-builder-nav.js",',
        '"/assets/engine/module-builder/module-builder-basic.js",',
        '"/assets/engine/module-builder/module-builder-clone.js",',
        '"/assets/engine/module-builder/module-builder-sections.js",',
        '"/assets/engine/module-builder/module-builder-fields.js",',
        '"/assets/engine/module-builder/module-builder-relations.js",',
        '"/assets/engine/module-builder/module-builder-preview.js",',
        '"/assets/engine/module-builder/module-builder-executor.js",',
        '"/assets/engine/module-builder/module-builder.js",',
        '"/assets/modules/modules/modules-manager.js"],',
        '"detail_styles":["/assets/engine/module-builder/module-builder-stepper.css",',
        '"/assets/engine/module-builder/module-builder-tiles.css"],',
        '"detail_scripts":["/assets/engine/icons-catalog.js",',
        '"/assets/engine/module-fields/field-wizard-catalog.js",',
        '"/assets/engine/module-fields/field-wizard-picklist.js",',
        '"/assets/engine/module-fields/field-wizard-data.js",',
        '"/assets/engine/module-fields/field-wizard-modal.js",',
        '"/assets/engine/module-builder/module-wizard-catalog.js",',
        '"/assets/engine/module-builder/module-wizard-structure.js",',
        '"/assets/engine/module-builder/module-wizard-modal.js",',
        '"/assets/engine/module-fields/module-fields-delete.js",',
        '"/assets/engine/module-fields/module-fields-composite.js",',
        '"/assets/engine/module-fields/module-fields-modal.js",',
        '"/assets/engine/module-fields/module-fields-row.js",',
        '"/assets/engine/module-fields/module-fields-table.js",',
        '"/assets/engine/module-fields.js",',
        '"/assets/engine/relations/module-relations-filters.js",',
        '"/assets/engine/relations/module-relations-picklists.js",',
        '"/assets/engine/module-relations.js"]}'
    )
WHERE `name` = 'system_modules';

UPDATE `p_core_module_records`
SET `assets_json` = CONCAT(
    '{"wizard_edit_class":"btn-edit-field-wizard",',
    '"wizard_edit_label":"Edit field (Wizard)",',
    '"grid_styles":["/assets/engine/module-builder/module-builder-stepper.css",',
    '"/assets/engine/module-builder/module-builder-tiles.css"],',
    '"grid_scripts":["/assets/engine/module-fields/field-wizard-catalog.js",',
    '"/assets/engine/module-fields/field-wizard-picklist.js",',
    '"/assets/engine/module-fields/field-wizard-data.js",',
    '"/assets/engine/module-fields/field-wizard-modal.js"],',
    '"detail_styles":["/assets/engine/module-builder/module-builder-stepper.css",',
    '"/assets/engine/module-builder/module-builder-tiles.css"],',
    '"detail_scripts":["/assets/engine/module-fields/field-wizard-catalog.js",',
    '"/assets/engine/module-fields/field-wizard-picklist.js",',
    '"/assets/engine/module-fields/field-wizard-data.js",',
    '"/assets/engine/module-fields/field-wizard-modal.js"],',
    '"create_scripts":["/assets/engine/module-fields/field-form-manager.js"],',
    '"edit_scripts":["/assets/engine/module-fields/field-form-manager.js"]}'
)
WHERE `name` = 'system_fields';

UPDATE `p_core_module_records`
SET `workspace_partial` = 'engine/partials/structure_hierarchy_board.twig',
    `assets_json` = CONCAT(
        '{"tree_label":"Hierarchy","tree_icon":"bi bi-diagram-3","supports_hierarchy_modal":true,',
        '"capability_exclusive_storefront_default":true,',
        '"tree_scripts":["/assets/vendor/echarts/echarts.min.js",',
        '"/assets/modules/structure/structure-hierarchy-tree.js"],',
        '"detail_styles":["/assets/vendor/leaflet/leaflet.css",',
        '"/assets/modules/structure/structure-map.css"],',
        '"detail_scripts":["/assets/vendor/leaflet/leaflet.js",',
        '"/assets/modules/structure/structure-map.js"],',
        '"edit_styles":["/assets/vendor/leaflet/leaflet.css"]}'
    )
WHERE `name` = 'system_structure';

UPDATE `p_core_module_records`
SET `workspace_partial` = 'engine/partials/settings_configuration_board.twig',
    `assets_json` = CONCAT(
        '{"tree_label":"Configuration","tree_icon":"bi bi-sliders2",',
        '"grid_styles":["/assets/modules/settings/settings-configuration.css"],',
        '"tree_scripts":["/assets/modules/settings/settings-configuration-validator.js",',
        '"/assets/modules/settings/settings-configuration-renderers.js",',
        '"/assets/modules/settings/settings-configuration-manager.js"]}'
    )
WHERE `name` = 'settings_parameters';

UPDATE `p_core_module_records`
SET `workspace_partial` = '@Automation/partials/workflows_manager_board.twig',
    `assets_json` = CONCAT(
        '{"configuration_param":"workflow_id",',
        '"grid_styles":["/assets/css/workflow/workflow_editor.css"],',
        '"tree_scripts":["/assets/js/workflow/ammonly-dag-renderer.js",',
        '"/assets/js/workflow/ammonly-dag-canvas.js",',
        '"/assets/js/workflow/workflow_nodes.js",',
        '"/assets/js/workflow/workflow_editor.js",',
        '"/assets/engine/workflow_wizard.js",',
        '"/assets/engine/workflow_suite.js",',
        '"/assets/modules/workflows/workflow-command-picker.js",',
        '"/assets/modules/workflows/workflows-manager.js"]}'
    )
WHERE `name` = 'workflows';

UPDATE `p_core_module_records`
SET `workspace_partial` = '@Automation/partials/checklist_manager_board.twig',
    `assets_json` = CONCAT(
        '{"grid_styles":["/assets/css/checklist/checklist.css"],',
        '"tree_scripts":["/assets/engine/record/filter-builder-conditions.js",',
        '"/assets/modules/checklist/checklist-designer-renderers.js",',
        '"/assets/modules/checklist/checklist-designer.js"]}'
    )
WHERE `name` = 'checklist';

UPDATE `p_core_module_records`
SET `workspace_partial` = '@Automation/partials/workflow_wizard_board.twig',
    `assets_json` = CONCAT(
        '{"tree_label":"Wizard","tree_icon":"bi bi-magic",',
        '"tree_scripts":["/assets/engine/workflow_wizard.js","/assets/engine/workflow_suite.js"]}'
    )
WHERE `name` = 'sync_profiles';

UPDATE `p_core_module_records`
SET `workspace_partial` = 'engine/partials/languages_manager_board.twig',
    `assets_json` = CONCAT(
        '{"tree_scripts":["/assets/engine/language-translations-renderers.js",',
        '"/assets/modules/languages/languages-manager.js"]}'
    )
WHERE `name` = 'system_languages';

UPDATE `p_core_module_records`
SET `workspace_partial` = 'engine/partials/cron_manager_board.twig',
    `assets_json` = CONCAT(
        '{"tree_scripts":["/assets/vendor/echarts/echarts.min.js",',
        '"/assets/engine/grid/chart-widget-options.js",',
        '"/assets/engine/grid/chart-widget-engine.js",',
        '"/assets/modules/cron/cron-manager.js"]}'
    )
WHERE `name` = 'automation_cron';

UPDATE `p_core_module_records`
SET `workspace_partial` = 'engine/partials/picklists_manager_board.twig',
    `assets_json` = CONCAT(
        '{"tree_scripts":["/assets/engine/picklist/picklist-icon-picker.js",',
        '"/assets/engine/picklist/picklist-modal.js",',
        '"/assets/engine/record/picklist-stage-metadata.js",',
        '"/assets/engine/picklist/picklist-table.js",',
        '"/assets/modules/picklists/picklists-manager.js"],',
        '"detail_scripts":["/assets/engine/icons-catalog.js",',
        '"/assets/engine/picklist/picklist-icon-picker.js",',
        '"/assets/engine/picklist/picklist-modal.js",',
        '"/assets/engine/record/picklist-stage-metadata.js",',
        '"/assets/engine/picklist/picklist-table.js",',
        '"/assets/engine/picklist-values.js"]}'
    )
WHERE `name` = 'system_picklists';

UPDATE `p_core_module_records`
SET `workspace_partial` = 'engine/partials/tags_manager_board.twig',
    `assets_json` = CONCAT(
        '{"tree_scripts":["/assets/modules/tags/tags-manager-renderers.js",',
        '"/assets/modules/tags/tags-manager.js"],',
        '"detail_scripts":["/assets/engine/tags/tag-values-manager.js"]}'
    )
WHERE `name` = 'system_tags';

UPDATE `p_core_module_records`
SET `workspace_partial` = 'engine/partials/sharing_manager_board.twig',
    `assets_json` = '{"tree_scripts":["/assets/modules/security/sharing-manager.js"]}'
WHERE `name` = 'system_sharing';

UPDATE `p_core_module_records`
SET `type` = 'dynamic'
WHERE `name` IN ('maps', 'pricing_lookup', 'shop_catalog', 'shop_cart');

UPDATE `p_core_module_records`
SET `has_list` = 0, `has_grid` = 0
WHERE `name` = 'shop_cart';

UPDATE `p_core_module_records`
SET `assets_json` = JSON_COMPACT(
    JSON_MERGE_PATCH(COALESCE(NULLIF(`assets_json`, ''), '{}'), '{"disable_engine_create":true}')
)
WHERE `name` IN (
    'automation_queue', 'data_mapping', 'server_instances',
    'shop_companies', 'shop_contacts', 'shop_orders', 'shop_inquiries', 'shop_tickets'
);
