-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/ViewTemplates - Default Filters (Module 1080)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `co_owners`, `created_by`, `owner`)
VALUES
(1080, 'all', 'All', 'bi bi-layout-text-window-reverse',
 '["name","code","package_code","view_type","header_variant","is_default","is_active"]',
 'id', 'ASC', 25, 1, 1, 'public', NULL, NULL, 1, 1),
(1080, 'storefront_themes', 'Storefront Themes', 'bi bi-shop text-success',
 '["name","code","package_code","view_type","header_variant","color_primary","font_family","is_default","is_active"]',
 'id', 'ASC', 25, 0, 1, 'public',
 '[{"field":"view_type","operator":"=","value":"storefront_theme"}]', NULL, 1, 1),
(1080, 'tabler_ui', 'Tabler UI', 'bi bi-palette text-primary',
 '["name","code","package_code","view_type","layout_mode","widgets_enabled","is_default","is_active"]',
 'id', 'ASC', 25, 0, 1, 'public',
 '[{"field":"package_code","operator":"=","value":"layout_tabler"}]', NULL, 1, 1),
(1080, 'storefront_pro', 'Orbital Pro & Views', 'bi bi-window-stack text-info',
 '["name","code","package_code","view_type","layout_mode","widgets_enabled","is_default","is_active"]',
 'id', 'ASC', 25, 0, 1, 'public',
 '[{"field":"package_code","operator":"=","value":"template_storefront_pro"}]', NULL, 1, 1),
(1080, 'storefront_atelier', 'Atelier Editorial', 'bi bi-journal-richtext text-warning',
 '["name","code","package_code","view_type","header_variant","is_default","is_active"]',
 'id', 'ASC', 25, 0, 1, 'public',
 '[{"field":"package_code","operator":"=","value":"template_storefront_atelier"}]', NULL, 1, 1),
(1080, 'storefront_bento', 'Pulse Bento', 'bi bi-grid-1x2-fill text-teal',
 '["name","code","package_code","view_type","header_variant","is_default","is_active"]',
 'id', 'ASC', 25, 0, 1, 'public',
 '[{"field":"package_code","operator":"=","value":"template_storefront_bento"}]', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`          = VALUES(`label`),
    `icon_class`     = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `conditions`     = VALUES(`conditions`),
    `default_sort`   = VALUES(`default_sort`),
    `is_default`     = VALUES(`is_default`);
