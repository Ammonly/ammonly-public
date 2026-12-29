-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('cost_invoices_corrections', 'Cost Corrections', 72, 72, 'corrected_cost_invoice_id',
 NULL, '1:M', '["create","refresh"]', 1, 10, 1, 1),
('companies_cost_invoices', 'Cost Invoices', 39, 72, 'company_id',
 NULL, '1:M', '["create","refresh"]', 1, 50, 1, 1),
('suppliers_cost_invoices', 'Cost Invoices', 96, 72, 'supplier_id',
 NULL, '1:M', '["create","refresh"]', 1, 30, 1, 1),
('contracts_cost_invoices', 'Cost Invoices', 51, 72, 'contract_id',
 NULL, '1:M', '["create","refresh"]', 1, 38, 1, 1),
('projects_cost_invoices', 'Project Costs (Invoices)', 75, 72, 'project_id',
 NULL, '1:M', '["create","refresh"]', 1, 48, 1, 1),
('bank_accounts_cost_invoices', 'Cost Invoices', 110, 72, 'supplier_bank_account_id',
 NULL, '1:M', '["refresh"]', 1, 15, 1, 1),
('documents_cost_invoices', 'Cost Invoices', 79, 72, 'source_scan_document_id',
 NULL, '1:M', '["refresh"]', 1, 20, 1, 1)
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
('cost_invoices_payments', 'Payments & Settlements', '[72]', '[74]', 't2_rel_cost_invoices_payments_records',
 'M:M', 'detail', 25, '["create","select","refresh"]', 1, 15, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_ids` = VALUES(`source_module_ids`),
    `target_module_ids` = VALUES(`target_module_ids`),
    `intermediate_table` = VALUES(`intermediate_table`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `sort_order` = VALUES(`sort_order`);
