-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Contracts - Filters (Module 2051)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `co_owners`, `created_by`, `owner`)
VALUES
(2051, 'all', 'All Contracts', 'bi bi-file-earmark-ruled',
 '["contract_no","contract_name","company_id","contract_type","contract_status","sla_level","end_date"]',
 'id', 'DESC', 15, 1, 1, 'public', NULL, NULL, 1, 1),
(2051, 'active', 'Active Contracts', 'bi bi-shield-check',
 '["contract_no","contract_name","company_id","contract_status","sla_level","start_date","end_date"]',
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"contract_status","operator":"equals","value":"active"}]', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`          = VALUES(`label`),
    `icon_class`     = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `default_sort`   = VALUES(`default_sort`),
    `default_order`  = VALUES(`default_order`),
    `conditions`     = VALUES(`conditions`);
