-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Invoices - Full 1:M & M:M Relational Lineage Graph
-- Modules: #86, #66, #69, #73, #70, #72, #74, #110, #39, #38, #96, #51, #75, #82
-- ============================================================================

-- Retire legacy CRM #71 ksef_sync_logs and redundant recipient tab (Company #39 deduplicates all 3 party roles)
DELETE FROM `p_core_relation_1m_records`
WHERE `name` IN ('invoices_ksef_logs', 'companies_recipient_invoices') OR `target_module_id` = 71;

INSERT INTO `p_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
-- 1. Commercial-to-Fiscal Document Lineage Chain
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
('cost_invoices_corrections', 'Cost Corrections', 72, 72, 'corrected_cost_invoice_id',
 NULL, '1:M', '["create","refresh"]', 1, 10, 1, 1),

-- 2. Client 360 Finance Relations (Companies #39, Contacts #38, Suppliers #96)
('companies_proformas', 'Proforma Invoices', 39, 73, 'company_id',
 NULL, '1:M', '["create","refresh"]', 1, 46, 1, 1),
('companies_invoices', 'Sales Invoices', 39, 70, 'company_id',
 NULL, '1:M', '["create","refresh"]', 1, 48, 1, 1),
('companies_cost_invoices', 'Cost Invoices', 39, 72, 'company_id',
 NULL, '1:M', '["create","refresh"]', 1, 50, 1, 1),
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

('suppliers_cost_invoices', 'Cost Invoices', 96, 72, 'supplier_id',
 NULL, '1:M', '["create","refresh"]', 1, 30, 1, 1),
('suppliers_payments', 'Outgoing Payments', 96, 74, 'supplier_id',
 NULL, '1:M', '["create","refresh"]', 1, 32, 1, 1),
('suppliers_bank_accounts', 'Bank Accounts', 96, 110, 'supplier_id',
 NULL, '1:M', '["create","refresh"]', 1, 34, 1, 1),

-- 3. Contracts (#51), Projects (#75), Tickets (#50) & Bank Accounts (#110)
('contracts_proformas', 'Proforma Invoices', 51, 73, 'contract_id',
 NULL, '1:M', '["create","refresh"]', 1, 32, 1, 1),
('contracts_invoices', 'Sales Invoices', 51, 70, 'contract_id',
 NULL, '1:M', '["create","refresh"]', 1, 35, 1, 1),
('contracts_cost_invoices', 'Cost Invoices', 51, 72, 'contract_id',
 NULL, '1:M', '["create","refresh"]', 1, 38, 1, 1),
('projects_proformas', 'Proforma Invoices', 75, 73, 'project_id',
 NULL, '1:M', '["create","refresh"]', 1, 42, 1, 1),
('projects_invoices', 'Sales Invoices', 75, 70, 'project_id',
 NULL, '1:M', '["create","refresh"]', 1, 45, 1, 1),
('projects_cost_invoices', 'Project Costs (Invoices)', 75, 72, 'project_id',
 NULL, '1:M', '["create","refresh"]', 1, 48, 1, 1),
('tickets_invoices', 'Billing Invoices', 50, 70, 'ticket_id',
 NULL, '1:M', '["refresh"]', 1, 45, 1, 1),
('structure_bank_accounts', 'Bank Accounts', 82, 110, 'structure_id',
 NULL, '1:M', '["create","refresh"]', 1, 30, 1, 1),
('bank_accounts_invoices', 'Sales Invoices', 110, 70, 'seller_bank_account_id',
 NULL, '1:M', '["refresh"]', 1, 10, 1, 1),
('bank_accounts_proformas', 'Proforma Invoices', 110, 73, 'seller_bank_account_id',
 NULL, '1:M', '["refresh"]', 1, 12, 1, 1),
('bank_accounts_cost_invoices', 'Cost Invoices', 110, 72, 'supplier_bank_account_id',
 NULL, '1:M', '["refresh"]', 1, 15, 1, 1),
('bank_accounts_payments', 'Payments & Settlements', 110, 74, 'bank_account_id',
 NULL, '1:M', '["refresh"]', 1, 20, 1, 1),
('invoices_proformas', 'Source Proforma Invoices', 70, 73, 'converted_invoice_id',
 NULL, '1:M', '["refresh"]', 1, 15, 1, 1),
('documents_cost_invoices', 'Cost Invoices', 79, 72, 'source_scan_document_id',
 NULL, '1:M', '["refresh"]', 1, 20, 1, 1),

-- 4. Helpdesk & Shop Projections
('helpdesk_companies_invoices', 'Invoices', 2039, 2070, 'company_id',
 NULL, '1:M', '["refresh"]', 1, 45, 1, 1),
('shop_orders_invoices', 'Invoices', 123, 141, 'order_id',
 NULL, '1:M', '["refresh"]', 1, 20, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `sort_order` = VALUES(`sort_order`);

-- 5. Many-to-Many (M:M) Payment Settlement & Advance Allocation Relations
INSERT INTO `p_core_relation_mm_records`
(`name`, `label`, `source_module_ids`, `target_module_ids`, `intermediate_table`,
 `relation_type`, `view_scope`, `record_limit`, `allowed_actions`, `is_active`,
 `sort_order`, `created_by`, `owner`)
VALUES
('invoices_payments', 'Payments & Settlements', '[70]', '[74]', 'c_rel_invoices_payments_records',
 'M:M', 'detail', 25, '["create","select","refresh"]', 1, 15, 1, 1),
('cost_invoices_payments', 'Payments & Settlements', '[72]', '[74]', 'c_rel_cost_invoices_payments_records',
 'M:M', 'detail', 25, '["create","select","refresh"]', 1, 15, 1, 1),
('proformas_payments', 'Payments & Settlements', '[73]', '[74]', 'c_rel_proformas_payments_records',
 'M:M', 'detail', 25, '["create","select","refresh"]', 1, 15, 1, 1),
('orders_payments', 'Payments & Settlements', '[69]', '[74]', 'c_rel_orders_payments_records',
 'M:M', 'detail', 25, '["create","select","refresh"]', 1, 18, 1, 1),
('invoices_settled_advances', 'Settled Advance Invoices (ZAL)', '[70]', '[70]', 'c_rel_invoice_advances',
 'M:M', 'detail', 25, '["select","refresh"]', 1, 12, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_ids` = VALUES(`source_module_ids`),
    `target_module_ids` = VALUES(`target_module_ids`),
    `intermediate_table` = VALUES(`intermediate_table`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `sort_order` = VALUES(`sort_order`);
