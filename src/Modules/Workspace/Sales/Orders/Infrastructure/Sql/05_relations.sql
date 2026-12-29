-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('companies_orders', 'Orders', 39, 69, 'company_id',
 NULL, '1:M', '["create","refresh"]', 1, 45, 1, 1),
('partners_orders', 'Orders', 40, 69, 'partner_id',
 NULL, '1:M', '["create","refresh"]', 1, 45, 1, 1),
('contacts_orders', 'Orders', 38, 69, 'contact_id',
 NULL, '1:M', '["create","refresh"]', 1, 45, 1, 1),
('opportunities_orders', 'Orders', 86, 69, 'opportunity_id',
 NULL, '1:M', '["create","refresh"]', 1, 20, 1, 1),
('quotes_orders', 'Orders', 66, 69, 'quote_id',
 NULL, '1:M', '["create","refresh"]', 1, 10, 1, 1),
('orders_carts', 'Carts', 69, 103, 'order_id',
 NULL, '1:M', '["refresh"]', 1, 30, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `allowed_actions` = VALUES(`allowed_actions`);
