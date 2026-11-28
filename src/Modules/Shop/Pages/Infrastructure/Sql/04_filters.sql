-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Pages - Default Filters (Module 128)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `co_owners`, `created_by`, `owner`)
VALUES
(128, 'all', 'All', 'bi bi-file-earmark-richtext',
 '["title","slug","category_id","excerpt","sort_order","is_active"]',
 'sort_order', 'ASC', 25, 1, 1, 'public', NULL, NULL, 1, 1),
(128, 'active', 'Published', 'bi bi-check-circle',
 '["title","slug","category_id","excerpt","sort_order","is_active"]',
 'sort_order', 'ASC', 25, 0, 1, 'public',
 '[{"field":"is_active","operator":"=","value":1}]', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `visible_fields` = VALUES(`visible_fields`),
    `default_sort` = VALUES(`default_sort`),
    `is_default` = VALUES(`is_default`);
