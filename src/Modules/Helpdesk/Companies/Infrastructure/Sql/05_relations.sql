-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Companies - 1:M Relations (Module 2039)
-- ============================================================================

INSERT INTO `p_core_relation_1m_records`
(`id`, `name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
(2001, 'hd_companies_tickets', 'Tickets', 2039, 2050, 'company_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 10, 1, 1),
(2002, 'hd_companies_contracts', 'SLA Contracts', 2039, 2051, 'company_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 20, 1, 1),
(2003, 'hd_companies_documents', 'Documents', 2039, 2079, 'company_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 30, 1, 1),
(2009, 'hd_companies_work_time', 'Work Time', 2039, 2078, 'company_id', NULL, '1:M',
 '["refresh"]', 1, 40, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`              = VALUES(`label`),
    `target_module_ids`  = VALUES(`target_module_ids`),
    `allowed_actions`    = VALUES(`allowed_actions`);
