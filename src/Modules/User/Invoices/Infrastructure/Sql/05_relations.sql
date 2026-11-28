-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Invoices - 1:M Relations (#70, #72, #71)
-- ============================================================================

INSERT INTO `p_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('orders_invoices', 'Invoices', 69, 70, 'order_id',
 NULL, '1:M', '["create","refresh"]', 1, 15, 1, 1),
('companies_invoices', 'Invoices', 39, 70, 'company_id',
 NULL, '1:M', '["create","refresh"]', 1, 48, 1, 1),
('contacts_invoices', 'Invoices', 38, 70, 'contact_id',
 NULL, '1:M', '["create","refresh"]', 1, 48, 1, 1),
('contracts_invoices', 'Invoices', 51, 70, 'contract_id',
 NULL, '1:M', '["create","refresh"]', 1, 35, 1, 1),
('invoices_corrections', 'Correction Invoices', 70, 70, 'corrected_invoice_id',
 NULL, '1:M', '["refresh"]', 1, 10, 1, 1),
('invoices_ksef_logs', 'KSeF Sync Logs', 70, 71, 'invoice_id',
 NULL, '1:M', '["refresh"]', 1, 20, 1, 1),
('suppliers_cost_invoices', 'Purchase Invoices', 96, 72, 'supplier_id',
 NULL, '1:M', '["create","refresh"]', 1, 30, 1, 1),
('helpdesk_companies_invoices', 'Invoices', 2039, 2070, 'company_id',
 NULL, '1:M', '["refresh"]', 1, 45, 1, 1),
('shop_orders_invoices', 'Invoices', 123, 141, 'order_id',
 NULL, '1:M', '["refresh"]', 1, 20, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `allowed_actions` = VALUES(`allowed_actions`);
