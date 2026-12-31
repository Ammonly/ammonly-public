-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Declarative UI Capabilities & Field Title Flags (Panel Tier 1 Continuation)
-- ============================================================================

UPDATE `t1_core_module_records`
SET `assets_json` = CONCAT(
    '{"detail_styles":["/assets/engine/gantt/ammonly-gantt.css"],',
    '"detail_scripts":["/assets/engine/gantt/ammonly-gantt-renderers.js",',
    '"/assets/engine/gantt/ammonly-gantt.js"]}'
)
WHERE `name` IN ('projects', 'project_stages');

UPDATE `t1_core_module_records`
SET `assets_json` = CONCAT(
    '{"supports_email_preview":true,',
    '"detail_styles":["/assets/css/email-preview.css"],',
    '"detail_scripts":["/assets/engine/mail/email-viewer-preview.js"]}'
)
WHERE `name` IN ('webmail', 'emails');

UPDATE `t1_core_module_records`
SET `assets_json` = '{"supports_instance_banner":true}'
WHERE `name` = 'user_mailboxes';

UPDATE `t1_core_module_records`
SET `assets_json` = CONCAT(
    '{"supports_translations_widget":true,',
    '"tree_scripts":["/assets/engine/language-translations-renderers.js",',
    '"/assets/modules/languages/languages-manager.js"]}'
)
WHERE `name` = 'system_languages';

UPDATE `t1_core_module_records`
SET `assets_json` = CONCAT(
    '{"supports_cron_activity":true,',
    '"tree_scripts":["/assets/vendor/echarts/echarts.min.js",',
    '"/assets/engine/grid/chart-widget-options.js",',
    '"/assets/engine/grid/chart-widget-engine.js",',
    '"/assets/modules/cron/cron-manager.js"]}'
)
WHERE `name` = 'automation_cron';

UPDATE `t1_core_module_records`
SET `assets_json` = '{"default_sections_layout":"accordion"}'
WHERE `name` = 'calendar';

UPDATE `t1_core_module_records`
SET `assets_json` = '{"supports_kb_publish":true}'
WHERE `name` = 'tickets';

UPDATE `t1_core_module_records`
SET `workspace_partial` = 'engine/partials/templates_manager_board.twig',
    `assets_json` = CONCAT(
        '{"create_full_width":true,"template_engine_kind":"pdf",',
        '"builder_url_prefix":"/pdf/templates/builder/",',
        '"tree_scripts":["/assets/modules/templates/templates-manager.js"],',
        '"create_styles":["/assets/vendor/gridstack/gridstack.min.css",',
        '"/assets/engine/template-builder/template-builder.css",',
        '"/assets/engine/template-builder/template-builder-paper.css"],',
        '"create_scripts":["/assets/vendor/gridstack/gridstack-all.js",',
        '"/assets/engine/template-builder/template-builder-defaults.js",',
        '"/assets/engine/template-builder/template-builder-wysiwyg.js",',
        '"/assets/engine/template-builder/template-builder-props-modal.js",',
        '"/assets/engine/template-builder/template-builder-ui.js",',
        '"/assets/engine/template-builder/template-builder.js"]}'
    )
WHERE `name` = 'pdf_templates';

UPDATE `t1_core_module_records`
SET `workspace_partial` = 'engine/partials/templates_manager_board.twig',
    `assets_json` = CONCAT(
        '{"create_full_width":true,"template_engine_kind":"mail",',
        '"builder_url_prefix":"/mail/templates/builder/",',
        '"tree_scripts":["/assets/modules/templates/templates-manager.js"],',
        '"create_styles":["/assets/vendor/gridstack/gridstack.min.css",',
        '"/assets/engine/template-builder/template-builder.css",',
        '"/assets/engine/template-builder/template-builder-paper.css"],',
        '"create_scripts":["/assets/vendor/gridstack/gridstack-all.js",',
        '"/assets/engine/template-builder/template-builder-defaults.js",',
        '"/assets/engine/template-builder/template-builder-wysiwyg.js",',
        '"/assets/engine/template-builder/template-builder-props-modal.js",',
        '"/assets/engine/template-builder/template-builder-ui.js",',
        '"/assets/engine/template-builder/template-builder.js"]}'
    )
WHERE `name` = 'mail_templates';

UPDATE `t1_core_module_records`
SET `workspace_partial` = 'engine/partials/storefront_theme_studio_board.twig',
    `assets_json` = CONCAT(
        '{"tree_label":"Theme Studio","tree_icon":"bi bi-palette2",',
        '"grid_styles":["/assets/modules/templates/cms-theme-studio.css"],',
        '"grid_scripts":["/assets/engine/record/template-import-modal.js"],',
        '"tree_scripts":["/assets/modules/templates/cms-theme-studio.js"],',
        '"edit_styles":["/assets/modules/templates/cms-theme-studio.css"],',
        '"create_styles":["/assets/modules/templates/cms-theme-studio.css"]}'
    )
WHERE `name` = 'view_templates';

UPDATE `t1_core_module_records`
SET `assets_json` = '{"grid_scripts":["/assets/engine/grid/grid-lockout-actions.js"]}'
WHERE `name` = 'account_lockouts';

UPDATE `t1_core_module_records`
SET `has_cards` = 1,
    `cards_config_json` = CONCAT(
        '{"avatar_field":"avatar_url","title_fields":["first_name","last_name"],',
        '"subtitle_field":"job_title","badge_field":"status",',
        '"body_fields":["email","phone","username","locale","timezone"],',
        '"density":"standard","show_labels":false,"hide_empty":true,"show_quick_actions":true}'
    ),
    `assets_json` = CONCAT(
        '{"has_cards":true,"tier_modules":{"panel":"panel.users",',
        '"workspace":"workspace.users","cms":"cms.users"},',
        '"detail_styles":["/assets/vendor/leaflet/leaflet.css",',
        '"/assets/modules/admin/administrator-security-tabs.css"],',
        '"detail_scripts":["/assets/vendor/leaflet/leaflet.js",',
        '"/assets/modules/admin/administrator-security-tabs.js"],',
        '"edit_styles":["/assets/vendor/leaflet/leaflet.css",',
        '"/assets/modules/admin/administrator-security-tabs.css"],',
        '"edit_scripts":["/assets/vendor/leaflet/leaflet.js",',
        '"/assets/modules/admin/administrator-security-tabs.js"]}'
    )
WHERE `name` = 'users';

UPDATE `t1_core_module_records`
SET `has_cards` = 1,
    `cards_config_json` = CONCAT(
        '{"avatar_field":null,"title_fields":["first_name","last_name"],',
        '"subtitle_field":"job_title","badge_field":"job_title",',
        '"body_fields":["organizations","email","phone","address_city","tags","owner"],',
        '"density":"standard","show_labels":false,"hide_empty":true,"show_quick_actions":true}'
    )
WHERE `name` = 'contacts';

UPDATE `t1_core_module_records`
SET `assets_json` = CONCAT(
    '{"detail_scripts":["/assets/engine/cms/cms-studio-snippets.js",',
    '"/assets/engine/cms/cms-visual-studio.js",',
    '"/assets/engine/cms/cms-form-studio.js",',
    '"/assets/engine/cms/cms-seo-and-versions-studio.js"],',
    '"create_scripts":["/assets/engine/cms/cms-studio-snippets.js",',
    '"/assets/engine/cms/cms-visual-studio.js",',
    '"/assets/engine/cms/cms-form-studio.js"],',
    '"edit_scripts":["/assets/engine/cms/cms-studio-snippets.js",',
    '"/assets/engine/cms/cms-visual-studio.js",',
    '"/assets/engine/cms/cms-form-studio.js",',
    '"/assets/engine/cms/cms-seo-and-versions-studio.js"]}'
)
WHERE `name` = 'cms_pages';

UPDATE `t1_core_module_records`
SET `workspace_partial` = 'engine/partials/categories_tree_board.twig',
    `assets_json` = CONCAT(
        '{"tree_label":"Category Tree","tree_icon":"bi bi-diagram-3",',
        '"tree_scripts":["/assets/modules/categories/categories-tree-manager.js"],',
        '"detail_scripts":["/assets/engine/cms/cms-studio-snippets.js",',
        '"/assets/engine/cms/cms-visual-studio.js",',
        '"/assets/engine/cms/cms-seo-and-versions-studio.js"],',
        '"create_scripts":["/assets/engine/cms/cms-studio-snippets.js",',
        '"/assets/engine/cms/cms-visual-studio.js"],',
        '"edit_scripts":["/assets/engine/cms/cms-studio-snippets.js",',
        '"/assets/engine/cms/cms-visual-studio.js",',
        '"/assets/engine/cms/cms-seo-and-versions-studio.js"]}'
    )
WHERE `name` IN ('categories', 'cms_categories');

UPDATE `t1_core_module_records`
SET `assets_json` = '{}'
WHERE `name` IN (
    'data_mapping', 'system_widgets', 'layout_widgets', 'system_record_views'
) AND `assets_json` IS NULL;

UPDATE `t1_core_module_records`
SET `has_kanban` = 1,
    `kanban_field_name` = 'campaign_status',
    `kanban_config_json` = '{"status_col":"campaign_status","name_col":"name","picklist_id":1052}',
    `calendar_config_json` = '{"title_col":"name","start_col":"start_date","end_col":"end_date"}'
WHERE `name` = 'campaigns';

UPDATE `t1_core_module_records`
SET `assets_json` = JSON_COMPACT(
    JSON_MERGE_PATCH(COALESCE(NULLIF(`assets_json`, ''), '{}'), '{"disable_engine_edit":true}')
)
WHERE `name` IN ('newsletter', 'forms');

UPDATE `t1_core_field_records`
SET `is_title` = 1
WHERE `field_key` IN (
    'name', 'subject', 'title', 'username', 'last_name', 'field_key', 'setting_key',
    'contract_name', 'project_name', 'stage_name', 'task_name', 'product_name',
    'service_name', 'digital_name', 'sold_item_name', 'order_number', 'quote_number',
    'cart_number', 'login_identifier', 'category_name', 'company_name', 'inquiry_number'
) AND `is_system` = 0;

UPDATE `t1_core_field_records`
SET `is_subtitle` = 1
WHERE `field_key` IN (
    'first_name', 'ticket_no', 'contract_no', 'campaign_no',
    'tax_identifier', 'code', 'sku', 'slug', 'vat_id'
)
  AND `is_system` = 0;

UPDATE `t1_core_module_records`
SET `workspace_partial` = 'engine/partials/structure_hierarchy_board.twig',
    `assets_json` = CONCAT(
        '{"tree_label":"Structure Tree","tree_icon":"bi bi-diagram-3","supports_hierarchy_modal":true,',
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

UPDATE `t1_core_module_records`
SET `workspace_partial` = 'engine/partials/settings_configuration_board.twig',
    `assets_json` = CONCAT(
        '{"tree_label":"Parameters Console","tree_icon":"bi bi-sliders2",',
        '"grid_styles":["/assets/modules/settings/settings-configuration.css"],',
        '"tree_scripts":["/assets/modules/settings/settings-configuration-validator.js",',
        '"/assets/modules/settings/settings-configuration-renderers.js",',
        '"/assets/modules/settings/settings-configuration-manager.js"]}'
    )
WHERE `name` = 'settings_parameters';

UPDATE `t1_core_module_records`
SET `workspace_partial` = '@Workflows/partials/workflows_manager_board.twig',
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

UPDATE `t1_core_module_records`
SET `workspace_partial` = '@Checklist/partials/checklist_manager_board.twig',
    `assets_json` = CONCAT(
        '{"grid_styles":["/assets/css/checklist/checklist.css"],',
        '"tree_scripts":["/assets/engine/record/filter-builder-conditions.js",',
        '"/assets/modules/checklist/checklist-designer-renderers.js",',
        '"/assets/modules/checklist/checklist-designer.js"]}'
    )
WHERE `name` = 'checklist';

UPDATE `t1_core_module_records`
SET `workspace_partial` = '@Workflows/partials/workflow_wizard_board.twig',
    `assets_json` = CONCAT(
        '{"tree_label":"Sync Wizard","tree_icon":"bi bi-magic",',
        '"tree_scripts":["/assets/engine/workflow_wizard.js","/assets/engine/workflow_suite.js"]}'
    )
WHERE `name` = 'sync_profiles';

UPDATE `t1_core_module_records`
SET `workspace_partial` = 'engine/partials/languages_manager_board.twig',
    `assets_json` = CONCAT(
        '{"supports_translations_widget":true,',
        '"tree_scripts":["/assets/engine/language-translations-renderers.js",',
        '"/assets/modules/languages/languages-manager.js"]}'
    )
WHERE `name` = 'system_languages';

UPDATE `t1_core_module_records`
SET `workspace_partial` = 'engine/partials/cron_manager_board.twig',
    `assets_json` = CONCAT(
        '{"supports_cron_activity":true,',
        '"tree_scripts":["/assets/vendor/echarts/echarts.min.js",',
        '"/assets/engine/grid/chart-widget-options.js",',
        '"/assets/engine/grid/chart-widget-engine.js",',
        '"/assets/modules/cron/cron-manager.js"]}'
    )
WHERE `name` = 'automation_cron';

UPDATE `t1_core_module_records`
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

UPDATE `t1_core_module_records`
SET `workspace_partial` = 'engine/partials/tags_manager_board.twig',
    `assets_json` = CONCAT(
        '{"tree_scripts":["/assets/modules/tags/tags-manager-renderers.js",',
        '"/assets/modules/tags/tags-manager.js"],',
        '"detail_scripts":["/assets/engine/tags/tag-values-manager.js"]}'
    )
WHERE `name` = 'system_tags';

UPDATE `t1_core_module_records`
SET `workspace_partial` = 'engine/partials/sharing_manager_board.twig',
    `assets_json` = '{"tree_scripts":["/assets/modules/security/sharing-manager.js"]}'
WHERE `name` = 'system_sharing';

UPDATE `t1_core_module_records`
SET `has_tree` = 1,
    `workspace_partial` = 'engine/partials/warehouses_tree_board.twig',
    `assets_json` = CONCAT(
        '{"tree_label":"Warehouse Tree","tree_icon":"bi bi-diagram-3",',
        '"tree_scripts":["/assets/modules/warehouses/warehouses-tree-manager.js"]}'
    )
WHERE `name` = 'warehouses';

UPDATE `t1_core_module_records`
SET `type` = 'dynamic'
WHERE `name` IN ('maps', 'pricing_lookup', 'cms_catalog', 'cms_cart');

UPDATE `t1_core_module_records`
SET `has_list` = 0, `has_grid` = 0
WHERE `name` = 'cms_cart';

UPDATE `t1_core_module_records`
SET `assets_json` = JSON_COMPACT(
    JSON_MERGE_PATCH(COALESCE(NULLIF(`assets_json`, ''), '{}'), '{"disable_engine_create":true}')
)
WHERE `name` IN (
    'automation_queue', 'data_mapping', 'server_instances',
    'cms_companies', 'cms_contacts', 'cms_orders', 'cms_inquiries', 'cms_tickets'
);
