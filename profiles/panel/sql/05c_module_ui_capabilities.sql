-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Declarative UI Capabilities & Field Title Flags (Panel Tier 1 Continuation)
-- ============================================================================

UPDATE `p_core_module_records`
SET `assets_json` = CONCAT(
    '{"detail_styles":["/assets/engine/gantt/ammonly-gantt.css"],',
    '"detail_scripts":["/assets/engine/gantt/ammonly-gantt-renderers.js",',
    '"/assets/engine/gantt/ammonly-gantt.js"]}'
)
WHERE `name` IN ('projects', 'project_stages');

UPDATE `p_core_module_records`
SET `assets_json` = CONCAT(
    '{"supports_email_preview":true,',
    '"detail_styles":["/assets/css/email-preview.css"],',
    '"detail_scripts":["/assets/engine/mail/email-viewer-preview.js"]}'
)
WHERE `name` IN ('webmail', 'emails');

UPDATE `p_core_module_records`
SET `assets_json` = '{"supports_instance_banner":true}'
WHERE `name` = 'user_mailboxes';

UPDATE `p_core_module_records`
SET `assets_json` = CONCAT(
    '{"supports_translations_widget":true,',
    '"tree_scripts":["/assets/engine/language-translations-renderers.js",',
    '"/assets/modules/languages/languages-manager.js"]}'
)
WHERE `name` = 'system_languages';

UPDATE `p_core_module_records`
SET `assets_json` = CONCAT(
    '{"supports_cron_activity":true,',
    '"tree_scripts":["/assets/vendor/echarts/echarts.min.js",',
    '"/assets/engine/grid/chart-widget-options.js",',
    '"/assets/engine/grid/chart-widget-engine.js",',
    '"/assets/modules/cron/cron-manager.js"]}'
)
WHERE `name` = 'automation_cron';

UPDATE `p_core_module_records`
SET `assets_json` = '{"default_sections_layout":"accordion"}'
WHERE `name` = 'calendar';

UPDATE `p_core_module_records`
SET `assets_json` = '{"supports_kb_publish":true}'
WHERE `name` = 'tickets';

UPDATE `p_core_module_records`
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

UPDATE `p_core_module_records`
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

UPDATE `p_core_module_records`
SET `workspace_partial` = 'engine/partials/storefront_theme_studio_board.twig',
    `assets_json` = CONCAT(
        '{"tree_label":"Theme Studio","tree_icon":"bi bi-palette2",',
        '"grid_styles":["/assets/modules/templates/storefront-theme-studio.css"],',
        '"grid_scripts":["/assets/engine/record/template-import-modal.js"],',
        '"tree_scripts":["/assets/modules/templates/storefront-theme-studio.js"],',
        '"edit_styles":["/assets/modules/templates/storefront-theme-studio.css"],',
        '"create_styles":["/assets/modules/templates/storefront-theme-studio.css"]}'
    )
WHERE `name` = 'view_templates';

UPDATE `p_core_module_records`
SET `assets_json` = '{"grid_scripts":["/assets/engine/grid/grid-lockout-actions.js"]}'
WHERE `name` = 'account_lockouts';

UPDATE `p_core_module_records`
SET `has_cards` = 1,
    `cards_config_json` = CONCAT(
        '{"avatar_field":"avatar_url","title_fields":["first_name","last_name"],',
        '"subtitle_field":"job_title","badge_field":"status",',
        '"body_fields":["email","phone","username","locale","timezone"],',
        '"density":"standard","show_labels":false,"hide_empty":true,"show_quick_actions":true}'
    ),
    `assets_json` = CONCAT(
        '{"has_cards":true,"tier_modules":{"panel":"panel.users","helpdesk":"helpdesk.users",',
        '"crm":"crm.users","shop":"shop.users"},',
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

UPDATE `p_core_module_records`
SET `has_cards` = 1,
    `cards_config_json` = CONCAT(
        '{"avatar_field":null,"title_fields":["first_name","last_name"],',
        '"subtitle_field":"job_title","badge_field":"helpdesk_role",',
        '"body_fields":["organizations","email","phone","address_city","tags","owner"],',
        '"density":"standard","show_labels":false,"hide_empty":true,"show_quick_actions":true}'
    )
WHERE `name` = 'contacts';

UPDATE `p_core_module_records`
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
WHERE `name` = 'shop_pages';

UPDATE `p_core_module_records`
SET `workspace_partial` = 'engine/partials/categories_tree_board.twig',
    `assets_json` = CONCAT(
        '{"tree_label":"Tree","tree_icon":"bi bi-diagram-3",',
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
WHERE `name` IN ('categories', 'shop_categories');

UPDATE `p_core_module_records`
SET `assets_json` = '{}'
WHERE `name` IN (
    'data_mapping', 'system_widgets', 'layout_widgets', 'system_record_views'
) AND `assets_json` IS NULL;

UPDATE `p_core_module_records`
SET `has_kanban` = 1,
    `kanban_field_name` = 'campaign_status',
    `kanban_config_json` = '{"status_col":"campaign_status","name_col":"name","picklist_id":1052}',
    `calendar_config_json` = '{"title_col":"name","start_col":"start_date","end_col":"end_date"}'
WHERE `name` = 'campaigns';

UPDATE `p_core_module_records`
SET `assets_json` = JSON_COMPACT(
    JSON_MERGE_PATCH(COALESCE(NULLIF(`assets_json`, ''), '{}'), '{"disable_engine_edit":true}')
)
WHERE `name` IN ('newsletter', 'forms');

UPDATE `p_core_field_records`
SET `is_title` = 1
WHERE `field_key` IN (
    'name', 'subject', 'title', 'username', 'last_name', 'field_key', 'setting_key',
    'contract_name', 'project_name', 'stage_name', 'task_name', 'product_name',
    'service_name', 'digital_name', 'sold_item_name', 'order_number', 'quote_number',
    'cart_number', 'login_identifier', 'category_name', 'company_name', 'inquiry_number'
) AND `is_system` = 0;

UPDATE `p_core_field_records`
SET `is_subtitle` = 1
WHERE `field_key` IN (
    'first_name', 'ticket_no', 'contract_no', 'campaign_no',
    'tax_identifier', 'code', 'sku', 'slug', 'vat_id'
)
  AND `is_system` = 0;
