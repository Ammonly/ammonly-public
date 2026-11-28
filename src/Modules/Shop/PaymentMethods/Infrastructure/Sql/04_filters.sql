-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/PaymentMethods - Default Filters (Module 136)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `co_owners`, `created_by`, `owner`)
VALUES
(136, 'all', 'All', 'bi bi-credit-card-2-front',
 '["name","code","provider","fee_gross","requires_b2b","is_instant","bank_iban","sort_order","is_active"]',
 'sort_order', 'ASC', 25, 1, 1, 'public', NULL, NULL, 1, 1),
(136, 'active', 'Active', 'bi bi-check-circle',
 '["name","code","provider","fee_gross","requires_b2b","is_instant","bank_iban","sort_order","is_active"]',
 'sort_order', 'ASC', 25, 0, 1, 'public',
 '[{"field":"is_active","operator":"=","value":1}]', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `visible_fields` = VALUES(`visible_fields`),
    `default_sort` = VALUES(`default_sort`),
    `is_default` = VALUES(`is_default`);
