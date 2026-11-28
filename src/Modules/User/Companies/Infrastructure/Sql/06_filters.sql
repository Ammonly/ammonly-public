-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Companies - Filters (Module 39)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `co_owners`, `created_by`, `owner`)
VALUES
(39, 'all', 'All', 'bi bi-buildings',
 '["name","tax_identifier","status","email","phone","address_full","special_access"]',
 'name', 'ASC', 15, 1, 1, 'public', NULL, NULL, 1, 1),
(39, 'active', 'Active', 'bi bi-building-check',
 '["name","tax_identifier","status","email","phone","address_full","special_access"]',
 'name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"status","operator":"equals","value":"active"}]', NULL, 1, 1),
(39, 'favorites', 'My Favorites', 'bi bi-star-fill text-warning',
 '["is_favorite","name","tax_identifier","status","email","phone","address_full","special_access"]',
 'name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"is_favorite","operator":"equals","value":"1"}]', NULL, 1, 1),
(39, 'pinned', 'Pinned', 'bi bi-pin-angle-fill text-primary',
 '["is_pinned","name","tax_identifier","status","email","phone","address_full","special_access"]',
 'name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"is_pinned","operator":"equals","value":"1"}]', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `default_sort` = VALUES(`default_sort`),
    `default_order` = VALUES(`default_order`),
    `conditions` = VALUES(`conditions`);
