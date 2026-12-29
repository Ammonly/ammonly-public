-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Contacts - Filters (Module 38)
-- ============================================================================

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `created_by`, `owner`)
VALUES
(38, 'all', 'All', 'bi bi-person-lines-fill',
 CONCAT(
   '["first_name","last_name","organizations","job_title","email",',
   '"phone","campaigns","address_full","special_access"]'
 ),
 'first_name', 'ASC', 15, 1, 1, 'public', NULL, 1, 1),
(38, 'favorites', 'My Favorites', 'bi bi-star-fill text-warning',
 '["is_favorite","first_name","last_name","organizations","job_title","email","phone","special_access"]',
 'first_name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"is_favorite","operator":"equals","value":"1"}]', 1, 1),
(38, 'pinned', 'Pinned', 'bi bi-pin-angle-fill text-primary',
 '["is_pinned","first_name","last_name","organizations","job_title","email","phone","special_access"]',
 'first_name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"is_pinned","operator":"equals","value":"1"}]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `default_sort` = VALUES(`default_sort`),
    `default_order` = VALUES(`default_order`),
    `conditions` = VALUES(`conditions`);
