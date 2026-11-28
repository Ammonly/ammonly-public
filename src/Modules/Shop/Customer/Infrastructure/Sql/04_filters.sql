-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Customer - Default Filters (Module 125)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `co_owners`, `created_by`, `owner`)
VALUES
(125, 'all', 'All Customers', 'bi bi-people',
 CONCAT('["first_name","last_name","username","profile_id","access_id",',
        '"is_superuser","account_type","is_active","email"]'),
 'id', 'ASC', 25, 1, 1, 'public', NULL, NULL, 1, 1),
(125, 'b2b_customers', 'B2B Customers', 'bi bi-building',
 '["username","email","company_name","vat_id","phone","is_active"]',
 'id', 'DESC', 25, 0, 1, 'public',
 '[{"field":"account_type","operator":"eq","value":"b2b"}]', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `visible_fields` = VALUES(`visible_fields`),
    `default_sort` = VALUES(`default_sort`),
    `is_default` = VALUES(`is_default`),
    `conditions` = VALUES(`conditions`);
