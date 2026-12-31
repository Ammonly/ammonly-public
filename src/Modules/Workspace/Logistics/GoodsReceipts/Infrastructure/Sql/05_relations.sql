-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('suppliers_goods_receipts', 'Goods Receipts (PZ)', 96, 151, 'supplier_id',
 NULL, '1:M', '["create","refresh"]', 1, 45, 1, 1),
('cost_invoices_goods_receipts', 'Goods Receipts (PZ)', 72, 151, 'cost_invoice_id',
 NULL, '1:M', '["create","refresh"]', 1, 25, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `sort_order` = VALUES(`sort_order`);

INSERT INTO `t1_core_relation_mm_records`
(`name`, `label`, `source_module_ids`, `target_module_ids`, `intermediate_table`,
 `relation_type`, `view_scope`, `record_limit`, `allowed_actions`, `is_active`,
 `sort_order`, `created_by`, `owner`)
VALUES
('goods_receipts_contacts', 'Contacts', '[151]', '[38]', 't2_rel_goods_receipts_contacts_records',
 'M:M', 'detail', 25, '["create","select","refresh"]', 1, 15, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_ids` = VALUES(`source_module_ids`),
    `target_module_ids` = VALUES(`target_module_ids`),
    `intermediate_table` = VALUES(`intermediate_table`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `sort_order` = VALUES(`sort_order`);
