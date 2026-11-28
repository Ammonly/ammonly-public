-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/Notifications - Default Filters (Module 1050)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `co_owners`, `created_by`, `owner`)
VALUES
(1050, 'all', 'All', 'bi bi-bell',
 '["title","type","display_mode","language_code","publish_up","publish_down","special_access"]',
 'sort_order', 'ASC', 25, 1, 1, 'public', NULL, NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `visible_fields` = VALUES(`visible_fields`),
    `default_sort` = VALUES(`default_sort`),
    `default_order` = VALUES(`default_order`),
    `is_default` = VALUES(`is_default`);
