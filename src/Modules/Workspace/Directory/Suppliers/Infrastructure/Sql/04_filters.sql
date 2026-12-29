-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Suppliers (#96): Filters
-- ============================================================================

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`, `per_page`,
 `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(96, 'all', 'All', 'bi bi-list-check',
 '["name","short_name","slug","logo_url","tax_identifier","status","website","email","phone","is_public","sort_order",
 "description","special_access"]', 'name', 'ASC', 15, 1, 1, 'public', NULL, 1, 1),
(96, 'active', 'Active', 'bi bi-check-circle',
 '["name","short_name","slug","logo_url","tax_identifier","status","website","email","phone","is_public","sort_order",
 "description","special_access"]', 'name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"status","operator":"equals","value":"active"}]', 1, 1),
(96, 'favorites', 'Favorites', 'bi bi-star-fill text-warning',
 '["name","short_name","slug","logo_url","tax_identifier","status","website","email","phone","is_public","sort_order",
 "description","special_access"]', 'name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"is_pinned","operator":"equals","value":"1"}]', 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `visible_fields` = VALUES(`visible_fields`);
