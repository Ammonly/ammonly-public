-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/LayoutWidgets - Default Filters (Module 1081)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `co_owners`, `created_by`, `owner`)
VALUES
(1081, 'all', 'All Plugins', 'bi bi-plug',
 CONCAT(
     '["title","widget_type","widget_key","owner_module_id","position_code",',
     '"theme_name","display_variant","view_access","sort_order","is_active"]'
 ),
 'position_code', 'ASC', 50, 1, 1, 'public', NULL, NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `visible_fields` = VALUES(`visible_fields`),
    `default_sort` = VALUES(`default_sort`),
    `is_default` = VALUES(`is_default`);
