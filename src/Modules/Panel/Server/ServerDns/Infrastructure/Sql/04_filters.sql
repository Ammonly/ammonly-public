-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module DNS Servers (#1246): Filters
-- ============================================================================

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`, `per_page`,
 `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(1246, 'all', 'All', 'bi bi-list-check',
 '["id","name","ip_address","port","protocol","provider","is_default","status","special_access"]', 'name', 'ASC', 15,
 1, 1, 'public', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = `label`;
