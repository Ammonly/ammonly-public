-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Tickets - 1:M Relations (Module 2050)
-- ============================================================================

INSERT INTO `p_core_relation_1m_records`
(`id`, `name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
(2006, 'hd_tickets_documents', 'Documents', 2050, 2079, 'ticket_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 10, 1, 1),
(2007, 'hd_tickets_comments', 'Comments', 2050, 2085, 'ticket_id', NULL, '1:M',
 '["create","refresh"]', 1, 20, 1, 1),
(2008, 'hd_tickets_work_time', 'Work Time', 2050, 2078, 'ticket_id', NULL, '1:M',
 '["refresh"]', 1, 30, 1, 1),
(2012, 'hd_tickets_subtickets', 'Subtickets', 2050, 2050, 'parent_id', NULL, '1:M',
 '["create","refresh"]', 1, 15, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`              = VALUES(`label`),
    `target_module_ids`  = VALUES(`target_module_ids`),
    `allowed_actions`    = VALUES(`allowed_actions`);
