-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Declarative UI Capabilities (CRM Tier 3)
-- ============================================================================

UPDATE `c_core_module_records`
SET `assets_json` = CONCAT(
    '{"supports_email_preview":true,',
    '"detail_styles":["/assets/css/email-preview.css"],',
    '"detail_scripts":["/assets/engine/mail/email-viewer-preview.js"]}'
)
WHERE `name` IN ('webmail', 'emails');

UPDATE `c_core_module_records`
SET `assets_json` = '{"supports_instance_banner":true}'
WHERE `name` = 'user_mailboxes';

UPDATE `c_core_module_records`
SET `assets_json` = '{"default_sections_layout":"accordion"}'
WHERE `name` = 'calendar';

UPDATE `c_core_module_records`
SET `assets_json` = '{"supports_kb_publish":true}'
WHERE `name` = 'tickets';

UPDATE `c_core_module_records`
SET `has_cards` = 1,
    `cards_config_json` = CONCAT(
        '{"avatar_field":"avatar_url","title_fields":["first_name","last_name"],',
        '"subtitle_field":"job_title","badge_field":"status",',
        '"body_fields":["email","phone","username","locale","timezone"],',
        '"density":"standard","show_labels":false,"hide_empty":true,"show_quick_actions":true}'
    )
WHERE `name` = 'users';

UPDATE `c_core_module_records`
SET `has_cards` = 1,
    `cards_config_json` = CONCAT(
        '{"avatar_field":null,"title_fields":["first_name","last_name"],',
        '"subtitle_field":"job_title","badge_field":"helpdesk_role",',
        '"body_fields":["organizations","email","phone","address_city","tags","owner"],',
        '"density":"standard","show_labels":false,"hide_empty":true,"show_quick_actions":true}'
    )
WHERE `name` = 'contacts';

UPDATE `c_core_module_records`
SET `has_tree` = 1,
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
WHERE `name` = 'categories';
