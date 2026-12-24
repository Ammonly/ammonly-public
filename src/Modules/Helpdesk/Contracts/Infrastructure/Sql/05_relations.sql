-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Contracts - 1:M Relations (Module 2051)
-- ============================================================================

INSERT INTO `p_core_relation_1m_records`
(`id`, `name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
(2004, 'hd_contracts_tickets', 'Tickets', 2051, 2050, 'contract_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 10, 1, 1),
(2005, 'hd_contracts_documents', 'Documents', 2051, 2079, 'contract_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 20, 1, 1),
(2025, 'hd_contracts_sub_contracts', 'Sub-contracts', 2051, 2051, 'parent_id', NULL, '1:M',
 '["refresh"]', 1, 12, 1, 1),
(2026, 'hd_contracts_work_time', 'Work Time', 2051, 2078, 'contract_id', NULL, '1:M',
 '["refresh"]', 1, 30, 1, 1),
(2027, 'hd_contracts_invoices', 'Invoices', 2051, 2070, 'contract_id', NULL, '1:M',
 '["refresh"]', 1, 35, 1, 1),
(2028, 'hd_contracts_comments', 'Comments', 2051, 2085, 'contract_id', NULL, '1:M',
 '["create","refresh"]', 1, 50, 1, 1)
ON DUPLICATE KEY UPDATE
    `name`               = VALUES(`name`),
    `label`              = VALUES(`label`),
    `source_module_id`   = VALUES(`source_module_id`),
    `target_module_id`   = VALUES(`target_module_id`),
    `target_field_key`   = VALUES(`target_field_key`),
    `target_module_ids`  = VALUES(`target_module_ids`),
    `allowed_actions`    = VALUES(`allowed_actions`);
