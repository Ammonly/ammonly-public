-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Categories - Default Filters (Module 122)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `co_owners`, `created_by`, `owner`)
VALUES
(122, 'all', 'All', 'bi bi-diagram-3',
 '["category_name","slug","parent_id","description","sort_order","special_access"]',
 'sort_order', 'ASC', 25, 1, 1, 'public', NULL, NULL, 1, 1),
(122, 'active', 'Active', 'bi bi-check-circle',
 '["category_name","slug","parent_id","description","sort_order","special_access"]',
 'sort_order', 'ASC', 25, 0, 1, 'public',
 '[{"field":"special_access","operator":"=","value":1}]', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `visible_fields` = VALUES(`visible_fields`),
    `default_sort` = VALUES(`default_sort`),
    `is_default` = VALUES(`is_default`);
