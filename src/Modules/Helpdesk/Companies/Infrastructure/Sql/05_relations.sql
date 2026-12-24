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
 '["refresh"]', 1, 40, 1, 1),
(2021, 'hd_companies_sub_companies', 'Subsidiaries', 2039, 2039, 'parent_id', NULL, '1:M',
 '["refresh"]', 1, 12, 1, 1),
(2022, 'hd_companies_users', 'Users', 2039, 98, 'company_id', NULL, '1:M',
 '["refresh"]', 1, 15, 1, 1),
(2023, 'hd_companies_comments', 'Comments', 2039, 2085, 'company_id', NULL, '1:M',
 '["create","refresh"]', 1, 50, 1, 1),
(2024, 'hd_companies_process_targets', 'Process Targets', 2039, 2109, 'company_id', NULL, '1:M',
 '["refresh"]', 1, 55, 1, 1)
ON DUPLICATE KEY UPDATE
    `name`               = VALUES(`name`),
    `label`              = VALUES(`label`),
    `source_module_id`   = VALUES(`source_module_id`),
    `target_module_id`   = VALUES(`target_module_id`),
    `target_field_key`   = VALUES(`target_field_key`),
    `target_module_ids`  = VALUES(`target_module_ids`),
    `allowed_actions`    = VALUES(`allowed_actions`);
