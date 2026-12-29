-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Structure (#82): Filters
-- ============================================================================

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`, `per_page`,
 `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(82, 'active', 'Active Units', 'bi bi-check-circle',
 '["logo","name","parent_id","structure_type","is_storefront_default"]', 'sort_order', 'ASC', 20, 0, 1, 'public',
 '[{"field":"status","op":"eq","val":"active"}]', 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `visible_fields` = VALUES(`visible_fields`);
