-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Sold Items - Relations (Module 2092)
-- ============================================================================

INSERT INTO `p_core_relation_1m_records`
(`id`, `name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
(2010, 'h_companies_sold_items', 'Sold Items', 2039, 2092, 'company_id',
 NULL, '1:M', '["refresh"]', 1, 45, 1, 1),
(2011, 'h_contracts_sold_items', 'Sold Items', 2051, 2092, 'contract_id',
 NULL, '1:M', '["refresh"]', 1, 45, 1, 1),
(2029, 'hd_tickets_sold_items', 'Sold Items', 2050, 2092, 'ticket_id',
 NULL, '1:M', '["refresh"]', 1, 45, 1, 1),
(2030, 'hd_sold_items_tickets', 'Tickets', 2092, 2050, 'sold_item_id',
 NULL, '1:M', '["create","refresh"]', 1, 15, 1, 1)
ON DUPLICATE KEY UPDATE
    `name`             = VALUES(`name`),
    `label`            = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `allowed_actions`  = VALUES(`allowed_actions`),
    `is_active`        = 1;
