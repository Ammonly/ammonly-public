-- For full copyright and license information, please see the LICENSE.md file.

DELETE FROM `t1_core_relation_1m_records`
WHERE `name` IN ('invoices_ksef_logs', 'companies_recipient_invoices') OR `target_module_id` = 71;

INSERT INTO `t1_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('opportunities_proformas', 'Proforma Invoices', 86, 73, 'opportunity_id',
 NULL, '1:M', '["create","refresh"]', 1, 25, 1, 1),
('quotes_proformas', 'Proforma Invoices', 66, 73, 'quote_id',
 NULL, '1:M', '["create","refresh"]', 1, 12, 1, 1),
('quotes_invoices', 'Sales Invoices', 66, 70, 'quote_id',
 NULL, '1:M', '["refresh"]', 1, 15, 1, 1),
('orders_proformas', 'Proforma Invoices', 69, 73, 'order_id',
 NULL, '1:M', '["create","refresh"]', 1, 12, 1, 1),
('orders_invoices', 'Sales Invoices', 69, 70, 'order_id',
 NULL, '1:M', '["create","refresh"]', 1, 15, 1, 1),
('proformas_invoices', 'Generated Fiscal Invoices', 73, 70, 'proforma_id',
 NULL, '1:M', '["refresh"]', 1, 10, 1, 1),
('invoices_corrections', 'Correction Invoices', 70, 70, 'corrected_invoice_id',
 NULL, '1:M', '["refresh"]', 1, 10, 1, 1),
('companies_proformas', 'Proforma Invoices', 39, 73, 'company_id',
 NULL, '1:M', '["create","refresh"]', 1, 46, 1, 1),
('companies_invoices', 'Sales Invoices', 39, 70, 'company_id',
 NULL, '1:M', '["create","refresh"]', 1, 48, 1, 1),
('companies_payments', 'Payments & Settlements', 39, 74, 'company_id',
 NULL, '1:M', '["create","refresh"]', 1, 52, 1, 1),
('companies_bank_accounts', 'Bank Accounts', 39, 110, 'company_id',
 NULL, '1:M', '["create","refresh"]', 1, 54, 1, 1),
('contacts_proformas', 'Proforma Invoices', 38, 73, 'contact_id',
 NULL, '1:M', '["create","refresh"]', 1, 46, 1, 1),
('contacts_invoices', 'Sales Invoices', 38, 70, 'contact_id',
 NULL, '1:M', '["create","refresh"]', 1, 48, 1, 1),
('contacts_payments', 'Payments & Settlements', 38, 74, 'contact_id',
 NULL, '1:M', '["create","refresh"]', 1, 50, 1, 1),
('suppliers_bank_accounts', 'Bank Accounts', 96, 110, 'supplier_id',
 NULL, '1:M', '["create","refresh"]', 1, 34, 1, 1),
('contracts_proformas', 'Proforma Invoices', 51, 73, 'contract_id',
 NULL, '1:M', '["create","refresh"]', 1, 32, 1, 1),
('contracts_invoices', 'Sales Invoices', 51, 70, 'contract_id',
 NULL, '1:M', '["create","refresh"]', 1, 35, 1, 1),
('projects_proformas', 'Proforma Invoices', 75, 73, 'project_id',
 NULL, '1:M', '["create","refresh"]', 1, 42, 1, 1),
('projects_invoices', 'Sales Invoices', 75, 70, 'project_id',
 NULL, '1:M', '["create","refresh"]', 1, 45, 1, 1),
('tickets_invoices', 'Billing Invoices', 50, 70, 'ticket_id',
 NULL, '1:M', '["refresh"]', 1, 45, 1, 1),
('structure_bank_accounts', 'Bank Accounts', 82, 110, 'structure_id',
 NULL, '1:M', '["create","refresh"]', 1, 30, 1, 1),
('bank_accounts_invoices', 'Sales Invoices', 110, 70, 'seller_bank_account_id',
 NULL, '1:M', '["refresh"]', 1, 10, 1, 1),
('bank_accounts_proformas', 'Proforma Invoices', 110, 73, 'seller_bank_account_id',
 NULL, '1:M', '["refresh"]', 1, 12, 1, 1),
('bank_accounts_payments', 'Payments & Settlements', 110, 74, 'bank_account_id',
 NULL, '1:M', '["refresh"]', 1, 20, 1, 1),
('invoices_proformas', 'Source Proforma Invoices', 70, 73, 'converted_invoice_id',
 NULL, '1:M', '["refresh"]', 1, 15, 1, 1)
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
('invoices_payments', 'Payments & Settlements', '[70]', '[74]', 't2_rel_invoices_payments_records',
 'M:M', 'detail', 25, '["create","select","refresh"]', 1, 15, 1, 1),
('proformas_payments', 'Payments & Settlements', '[73]', '[74]', 't2_rel_proformas_payments_records',
 'M:M', 'detail', 25, '["create","select","refresh"]', 1, 15, 1, 1),
('orders_payments', 'Payments & Settlements', '[69]', '[74]', 't2_rel_orders_payments_records',
 'M:M', 'detail', 25, '["create","select","refresh"]', 1, 18, 1, 1),
('invoices_settled_advances', 'Settled Advance Invoices (ZAL)', '[70]', '[70]', 't2_rel_invoice_advances',
 'M:M', 'detail', 25, '["select","refresh"]', 1, 12, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_ids` = VALUES(`source_module_ids`),
    `target_module_ids` = VALUES(`target_module_ids`),
    `intermediate_table` = VALUES(`intermediate_table`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `sort_order` = VALUES(`sort_order`);
