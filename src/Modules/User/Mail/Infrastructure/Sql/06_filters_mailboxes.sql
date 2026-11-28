-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Mail - Default Filters for Modules 57 & 58
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(57, 'all', 'All', 'bi bi-mailbox',
 '["name","email","from_name","mail_server_id","sync_status","status","special_access"]',
 'name', 'ASC', 15, 1, 1, 'public', NULL, 1, 1),
(57, 'active', 'Active', 'bi bi-envelope-check',
 '["name","email","from_name","mail_server_id","sync_status","status","special_access"]',
 'name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"status","operator":"equals","value":"active"}]', 1, 1),
(58, 'all', 'All', 'bi bi-file-earmark-richtext',
 '["name","subject","category","code","language_code","status","special_access"]',
 'name', 'ASC', 15, 1, 1, 'public', NULL, 1, 1),
(58, 'active', 'Active', 'bi bi-file-earmark-check',
 '["name","subject","category","code","language_code","status","special_access"]',
 'name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"status","operator":"equals","value":"active"}]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `default_sort` = VALUES(`default_sort`),
    `default_order` = VALUES(`default_order`);
