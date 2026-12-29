-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/SoldItems - Relations (Module 92: Sold Items)
-- ============================================================================

INSERT INTO `t1_core_relation_1m_records`
(`id`, `name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
(29, 'orders_sold_items', 'Sold Items', 69, 92, 'order_id',
 NULL, '1:M', '["create","refresh"]', 1, 40, 1, 1),
(30, 'tickets_sold_items', 'Sold Items', 50, 92, 'ticket_id',
 NULL, '1:M', '["create","refresh"]', 1, 45, 1, 1)
ON DUPLICATE KEY UPDATE
    `name` = VALUES(`name`),
    `label` = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `is_active` = 1;
