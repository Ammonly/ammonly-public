-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Contracts (#51): Filters
-- ============================================================================

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`, `per_page`,
 `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(51, 'all', 'All Contracts', 'bi bi-file-earmark-text',
 '["contract_name","contract_no","company_id","contract_type","contract_status","sla_level","start_date","end_date",
 "owner","special_access"]', 'contract_name', 'ASC', 15, 1, 1, 'public', NULL, 1, 1),
(51, 'active', 'Active Contracts', 'bi bi-file-earmark-check',
 '["contract_name","contract_no","company_id","contract_type","sla_level","start_date","end_date","owner",
 "special_access"]', 'contract_name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"contract_status","operator":"equals","value":"active"}]', 1, 1),
(51, 'favorites', 'My Favorites', 'bi bi-star-fill text-warning',
 '["is_favorite","contract_name","contract_no","company_id","contract_status","start_date","end_date",
 "special_access"]', 'contract_name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"is_favorite","operator":"equals","value":"1"}]', 1, 1),
(51, 'pinned', 'Pinned', 'bi bi-pin-angle-fill text-primary',
 '["is_pinned","contract_name","contract_no","company_id","contract_status","start_date","end_date","special_access"]',
 'contract_name', 'ASC', 15, 0, 1, 'public', '[{"field":"is_pinned","operator":"equals","value":"1"}]', 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `visible_fields` = VALUES(`visible_fields`);
