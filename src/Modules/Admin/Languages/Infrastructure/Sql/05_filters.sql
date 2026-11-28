-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- System Module: Admin/Languages - Default Filters (Module 17)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `co_owners`, `created_by`, `owner`)
VALUES
(17, 'all', 'All', 'bi bi-translate',
 '["name","native_name","code","locale","package_name","version","is_default","is_active","sort_order"]',
 'sort_order', 'ASC', 25, 1, 1, 'public', NULL, NULL, 1, 1),
(17, 'active', 'Active', 'bi bi-check-circle text-success',
 '["name","native_name","code","locale","package_name","version","is_default","is_active","sort_order"]',
 'sort_order', 'ASC', 25, 0, 1, 'public',
 '[{"field":"is_active","operator":"=","value":1}]', NULL, 1, 1),
(17, 'inactive', 'Inactive', 'bi bi-pause-circle text-secondary',
 '["name","native_name","code","locale","package_name","version","is_default","is_active","sort_order"]',
 'sort_order', 'ASC', 25, 0, 1, 'public',
 '[{"field":"is_active","operator":"=","value":0}]', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`          = VALUES(`label`),
    `icon_class`     = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `conditions`     = VALUES(`conditions`),
    `default_sort`   = VALUES(`default_sort`),
    `is_default`     = VALUES(`is_default`);
