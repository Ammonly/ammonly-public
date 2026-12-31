-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('warehouses_subwarehouses', 'Sub-Warehouses', 150, 150, 'parent_id',
 NULL, '1:M', '["create","refresh"]', 1, 10, 1, 1),
('warehouses_goods_receipts', 'Goods Receipts (PZ)', 150, 151, 'warehouse_id',
 NULL, '1:M', '["create","refresh"]', 1, 20, 1, 1),
('warehouses_goods_issues', 'Goods Issues (WZ)', 150, 152, 'warehouse_id',
 NULL, '1:M', '["create","refresh"]', 1, 30, 1, 1),
('warehouses_internal_receipts', 'Internal Receipts (PW)', 150, 153, 'warehouse_id',
 NULL, '1:M', '["create","refresh"]', 1, 40, 1, 1),
('warehouses_internal_issues', 'Internal Issues (RW)', 150, 154, 'warehouse_id',
 NULL, '1:M', '["create","refresh"]', 1, 50, 1, 1),
('warehouses_returns', 'Warehouse Returns (ZW)', 150, 155, 'warehouse_id',
 NULL, '1:M', '["create","refresh"]', 1, 60, 1, 1),
('warehouses_transfers_out', 'Transfer Issues (MW)', 150, 156, 'warehouse_id',
 NULL, '1:M', '["create","refresh"]', 1, 70, 1, 1),
('warehouses_transfers_in', 'Transfer Receipts (MP)', 150, 157, 'warehouse_id',
 NULL, '1:M', '["create","refresh"]', 1, 80, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `sort_order` = VALUES(`sort_order`);
