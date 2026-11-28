-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Companies - Filters (Module 2039)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `co_owners`, `created_by`, `owner`)
VALUES
(2039, 'all', 'All Companies', 'bi bi-buildings',
 '["name","tax_identifier","status","email","phone","address_full","special_access"]',
 'name', 'ASC', 15, 1, 1, 'public', NULL, NULL, 1, 1),
(2039, 'active', 'Active', 'bi bi-building-check',
 '["name","tax_identifier","status","email","phone","address_full","special_access"]',
 'name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"status","operator":"equals","value":"active"}]', NULL, 1, 1),
(2039, 'favorites', 'My Favorites', 'bi bi-star-fill text-warning',
 '["is_favorite","name","tax_identifier","status","email","phone","address_full","special_access"]',
 'name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"is_favorite","operator":"equals","value":"1"}]', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`          = VALUES(`label`),
    `icon_class`     = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `default_sort`   = VALUES(`default_sort`),
    `default_order`  = VALUES(`default_order`),
    `conditions`     = VALUES(`conditions`);
