-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Declarative Module Capabilities, Assets & Field Title Flags (Shop Tier 4)
-- ============================================================================

UPDATE `s_core_module_records`
SET `has_nested_set` = 1,
    `has_tree` = 1,
    `workspace_partial` = 'engine/partials/categories_tree_board.twig',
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
WHERE `name` IN ('shop_categories', 'categories');

UPDATE `s_core_module_records`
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

UPDATE `s_core_module_records`
SET `calendar_config_json` = '{"title_col":"order_number","start_col":"order_date","end_col":"due_date"}'
WHERE `name` IN ('shop_orders', 'orders');

UPDATE `s_core_module_records`
SET `geocoding_config_json` = CONCAT(
    '{"enabled":true,"supports_map_link":true,"supports_bulk_map":true,"supports_bulk_trip":true}'
)
WHERE `name` IN ('shop_companies', 'shop_contacts');

UPDATE `s_core_module_records`
SET `has_cards` = 1,
    `cards_config_json` = CONCAT(
        '{"avatar_field":"avatar_url","title_fields":["first_name","last_name"],',
        '"subtitle_field":"job_title","badge_field":"status",',
        '"body_fields":["email","phone","username","timezone"],',
        '"density":"standard","show_labels":false,"hide_empty":true,"show_quick_actions":true}'
    )
WHERE `name` = 'users';

UPDATE `s_core_module_records`
SET `has_cards` = 1,
    `cards_config_json` = CONCAT(
        '{"avatar_field":null,"title_fields":["first_name","last_name"],',
        '"subtitle_field":"job_title","badge_field":"status",',
        '"body_fields":["email","phone","address_city"],',
        '"density":"standard","show_labels":false,"hide_empty":true,"show_quick_actions":true}'
    )
WHERE `name` = 'shop_contacts';

UPDATE `s_core_field_records`
SET `is_title` = 1
WHERE `field_key` IN (
    'name', 'subject', 'title', 'username', 'last_name', 'product_name',
    'service_name', 'category_name', 'company_name', 'order_number',
    'cart_number', 'inquiry_number', 'login_identifier'
) AND `is_system` = 0;

UPDATE `s_core_field_records`
SET `is_subtitle` = 1
WHERE `field_key` IN ('first_name', 'sku', 'slug', 'vat_id', 'tax_identifier', 'code')
  AND `is_system` = 0;

UPDATE `s_core_module_records`
SET `assets_json` = JSON_COMPACT(
    JSON_MERGE_PATCH(COALESCE(NULLIF(`assets_json`, ''), '{}'), '{"disable_engine_create":true}')
)
WHERE `name` IN ('shop_companies', 'shop_contacts', 'shop_orders', 'shop_inquiries', 'shop_tickets');
