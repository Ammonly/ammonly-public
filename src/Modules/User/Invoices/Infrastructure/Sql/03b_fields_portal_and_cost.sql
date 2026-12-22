-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Invoices - Field Definitions (#72 Cost, #2070 HD, #141 Shop)
-- ============================================================================

INSERT INTO `p_core_field_records`
(`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
-- ============================================================================
-- Module 72: CRM Purchase / Cost Invoices (KSeF Subject2 / QR / Manual)
-- ============================================================================
(72, 7201, 'internal_number', 'cinv.internal_number', 'Internal Number', 1005,
 1, 1, 1, 1, 0, 1, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '[auto]', '[auto]', 1, 1, 1),
(72, 7201, 'invoice_number', 'cinv.invoice_number', 'Supplier Invoice Number', 1001,
 1, 1, 1, 0, 0, 0, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'invoice_kind', 'cinv.invoice_kind', 'Invoice Kind', 6001,
 1, 1, 1, 0, 0, 0, 30, 370, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'VAT', NULL, 1, 1, 1),
(72, 7201, 'invoice_status', 'cinv.invoice_status', 'Approval Status', 6001,
 1, 1, 1, 0, 0, 0, 40, 371, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'verification', NULL, 1, 1, 1),
(72, 7201, 'acquisition_source', 'cinv.acquisition_source', 'Acquisition Source', 6001,
 1, 1, 0, 0, 0, 0, 45, 385, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'manual', NULL, 1, 1, 1),
(72, 7201, 'seller_nip', 'cinv.seller_nip', 'Supplier Tax ID (NIP)', 1001,
 1, 1, 1, 0, 0, 0, 50, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'seller_name', 'cinv.seller_name', 'Supplier Name', 1001,
 1, 1, 1, 0, 0, 0, 60, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'structure_id', 'cinv.structure_id', 'Receiving Organization Branch', 7001,
 1, 1, 0, 0, 0, 0, 65, NULL, 'system_structure', 'c_mod_structure_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'supplier_id', 'cinv.supplier_id', 'Linked Supplier', 7001,
 1, 1, 0, 0, 0, 0, 70, NULL, 'suppliers', 'c_mod_suppliers_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'company_id', 'cinv.company_id', 'Linked Company', 7001,
 1, 1, 0, 0, 0, 0, 75, NULL, 'companies', 'c_mod_companies_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'corrected_cost_invoice_id', 'cinv.corrected_cost_invoice_id', 'Corrected Cost Invoice', 7001,
 1, 1, 0, 0, 0, 0, 77, NULL, 'cost_invoices', 'c_mod_cost_invoices_records', 'id', 'invoice_number',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'project_id', 'cinv.project_id', 'Cost Project Allocation', 7001,
 1, 1, 0, 0, 0, 0, 78, NULL, 'projects', 'c_mod_projects_records', 'id', 'project_name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'contract_id', 'cinv.contract_id', 'Related Contract', 7001,
 1, 1, 0, 0, 0, 0, 79, NULL, 'contracts', 'c_mod_contracts_records', 'id', 'contract_name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'issue_date', 'cinv.issue_date', 'Issue Date', 4001,
 1, 1, 1, 0, 0, 0, 80, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'sale_date', 'cinv.sale_date', 'Sale Date', 4001,
 1, 1, 0, 0, 0, 0, 85, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'cost_category', 'cinv.cost_category', 'Accounting Cost Category', 1001,
 1, 1, 0, 0, 0, 0, 90, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

(72, 7202, 'currency', 'cinv.currency', 'Currency', 1001,
 1, 1, 0, 0, 0, 1, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7202, 'exchange_rate', 'cinv.exchange_rate', 'Exchange Rate', 2002,
 1, 0, 0, 0, 0, 1, 15, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1.000000', NULL, 1, 1, 1),
(72, 7202, 'subtotal', 'cinv.subtotal', 'Total Net', 3001,
 1, 1, 0, 0, 0, 1, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(72, 7202, 'tax_total', 'cinv.tax_total', 'Total VAT', 3001,
 1, 1, 0, 0, 0, 1, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(72, 7202, 'grand_total', 'cinv.grand_total', 'Total Gross', 3001,
 1, 1, 0, 0, 0, 1, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(72, 7202, 'paid_amount', 'cinv.paid_amount', 'Paid Amount', 3001,
 1, 0, 0, 0, 0, 1, 45, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(72, 7202, 'remaining_amount', 'cinv.remaining_amount', 'Remaining Balance', 3001,
 1, 1, 0, 0, 0, 1, 48, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(72, 7202, 'payment_status', 'cinv.payment_status', 'Payment Status', 6001,
 1, 1, 0, 0, 0, 0, 50, 374, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'unpaid', NULL, 1, 1, 1),
(72, 7202, 'payment_due_date', 'cinv.payment_due_date', 'Payment Due Date', 4001,
 1, 1, 0, 0, 0, 0, 60, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7202, 'supplier_bank_account_id', 'cinv.supplier_bank_account_id', 'Supplier Bank Account', 7001,
 1, 1, 0, 0, 0, 0, 65, NULL, 'bank_accounts', 'c_mod_bank_accounts_records', 'id', 'account_label',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7202, 'seller_iban', 'cinv.seller_iban', 'Supplier IBAN', 1001,
 0, 1, 0, 0, 0, 0, 70, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7202, 'is_split_payment_p18a', 'cinv.is_split_payment_p18a', 'Split Payment MPP', 5001,
 1, 1, 0, 0, 0, 0, 80, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(72, 7202, 'payments', 'cinv.id', 'Allocated Outgoing Payments', 7010,
 0, 1, 0, 0, 0, 1, 85, NULL, 'invoice_payments', 'c_mod_invoice_payments_records', 'id', 'payment_number', NULL,
 '{"pivot_table":"c_rel_cost_invoices_payments_records","source_fk":"cost_invoice_id","target_fk":"payment_id"}',
 NULL, NULL, NULL, 1, 1, 1),

(72, 7203, 'ksef_number', 'cinv.ksef_number', 'KSeF Number', 1001,
 1, 1, 0, 1, 0, 1, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7203, 'ksef_subject_role', 'cinv.ksef_subject_role', 'KSeF Subject Role', 6001,
 1, 1, 0, 0, 0, 1, 15, 386, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Subject2', NULL, 1, 1, 1),
(72, 7203, 'received_at', 'cinv.received_at', 'Received from KSeF At', 4002,
 1, 1, 0, 0, 0, 1, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7203, 'expected_xml_sha256', 'cinv.expected_xml_sha256', 'QR Expected XML SHA-256', 1001,
 0, 1, 0, 0, 0, 1, 22, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7203, 'source_scan_document_id', 'cinv.source_scan_document_id', 'Scanned PDF / Image Document', 7001,
 1, 1, 0, 0, 0, 0, 25, NULL, 'documents', 'c_mod_documents_records', 'id', 'document_name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7203, 'description', 'cinv.description', 'Accounting Notes', 1002,
 0, 0, 0, 0, 0, 0, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

(72, 7204, 'id', 'cinv.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7204, 'is_shared', 'cinv.is_shared', 'Shared', 5001,
 1, 1, 0, 0, 1, 0, 905, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(72, 7204, 'owner', 'cinv.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 910, NULL, 'users', 'c_mod_users_records', 'id', 'username',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7204, 'co_owners', 'cinv.co_owners', 'Co-owners', 7005,
 0, 1, 0, 0, 0, 0, 920, NULL, 'users', 'c_mod_users_records', 'id', 'username',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7204, 'created_by', 'cinv.created_by', 'Created By', 7004,
 1, 1, 0, 0, 1, 1, 930, NULL, 'users', 'c_mod_users_records', 'id', 'username',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7204, 'created_at', 'cinv.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 940, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7204, 'special_access', 'cinv.special_access', 'Special Access', 6010,
 1, 1, 0, 0, 1, 1, 960, 80, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),

-- ============================================================================
-- Module 2070: Helpdesk Portal Shared Invoices
-- ============================================================================
(2070, 20701, 'invoice_number', 'hinv.invoice_number', 'Invoice Number', 1001,
 1, 1, 1, 1, 0, 1, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(2070, 20701, 'invoice_kind', 'hinv.invoice_kind', 'Invoice Kind', 6001,
 1, 1, 1, 0, 0, 1, 20, 370, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'VAT', NULL, 1, 1, 1),
(2070, 20701, 'company_id', 'hinv.company_id', 'Company', 7001,
 1, 1, 0, 0, 0, 1, 30, NULL, 'companies', 'h_mod_companies_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(2070, 20701, 'issue_date', 'hinv.issue_date', 'Issue Date', 4001,
 1, 1, 1, 0, 0, 1, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(2070, 20701, 'payment_due_date', 'hinv.payment_due_date', 'Payment Due Date', 4001,
 1, 1, 0, 0, 0, 1, 50, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(2070, 20702, 'payment_status', 'hinv.payment_status', 'Payment Status', 6001,
 1, 1, 1, 0, 0, 1, 10, 374, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'unpaid', NULL, 1, 1, 1),
(2070, 20702, 'subtotal', 'hinv.subtotal', 'Total Net', 3001,
 1, 0, 1, 0, 0, 1, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(2070, 20702, 'tax_total', 'hinv.tax_total', 'Total VAT', 3001,
 1, 0, 1, 0, 0, 1, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(2070, 20702, 'grand_total', 'hinv.grand_total', 'Total Gross', 3001,
 1, 1, 1, 0, 0, 1, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(2070, 20702, 'currency', 'hinv.currency', 'Currency', 1001,
 1, 1, 1, 0, 0, 1, 50, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(2070, 20702, 'ksef_number', 'hinv.ksef_number', 'KSeF Number', 1001,
 1, 1, 0, 0, 0, 1, 60, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(2070, 20703, 'id', 'hinv.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(2070, 20703, 'is_shared', 'hinv.is_shared', 'Shared', 5001,
 1, 1, 0, 0, 1, 1, 905, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(2070, 20703, 'special_access', 'hinv.special_access', 'Special Access', 6010,
 1, 1, 0, 0, 1, 1, 960, 80, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),

-- ============================================================================
-- Module 141: Shop Storefront Customer Invoices (Disabled by Default)
-- ============================================================================
(141, 14101, 'invoice_number', 'sinv.invoice_number', 'Invoice Number', 1001,
 1, 1, 1, 1, 0, 1, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(141, 14101, 'invoice_kind', 'sinv.invoice_kind', 'Invoice Kind', 6001,
 1, 1, 1, 0, 0, 1, 20, 370, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'VAT', NULL, 1, 1, 1),
(141, 14101, 'order_id', 'sinv.order_id', 'Order', 7001,
 1, 1, 0, 0, 0, 1, 30, NULL, 'shop_orders', 's_mod_orders_records', 'id', 'order_number',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(141, 14101, 'issue_date', 'sinv.issue_date', 'Issue Date', 4001,
 1, 1, 1, 0, 0, 1, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(141, 14102, 'payment_status', 'sinv.payment_status', 'Payment Status', 6001,
 1, 1, 1, 0, 0, 1, 10, 374, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'paid', NULL, 1, 1, 1),
(141, 14102, 'grand_total', 'sinv.grand_total', 'Total Gross', 3001,
 1, 1, 1, 0, 0, 1, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(141, 14102, 'currency', 'sinv.currency', 'Currency', 1001,
 1, 1, 1, 0, 0, 1, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(141, 14102, 'ksef_number', 'sinv.ksef_number', 'KSeF Number', 1001,
 1, 1, 0, 0, 0, 1, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(141, 14103, 'id', 'sinv.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(141, 14103, 'is_shared', 'sinv.is_shared', 'Shared', 5001,
 1, 1, 0, 0, 1, 1, 905, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(141, 14103, 'special_access', 'sinv.special_access', 'Special Access', 6010,
 1, 1, 0, 0, 1, 1, 960, 80, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`             = VALUES(`label`),
    `column_expression` = VALUES(`column_expression`),
    `uitype_id`         = VALUES(`uitype_id`),
    `is_mandatory`      = VALUES(`is_mandatory`),
    `is_readonly`       = VALUES(`is_readonly`),
    `default_value`     = VALUES(`default_value`),
    `section_id`        = VALUES(`section_id`),
    `picklist_id`       = VALUES(`picklist_id`),
    `sort_order`        = VALUES(`sort_order`);

UPDATE `p_core_field_records`
SET `hidden_views` = 'create,edit'
WHERE `module_id` = 72
  AND `field_key` IN (
      'internal_number', 'currency', 'exchange_rate', 'subtotal', 'tax_total', 'grand_total',
      'paid_amount', 'remaining_amount', 'payment_status', 'payments', 'ksef_number', 'received_at'
  );

UPDATE `p_core_field_records`
SET `hidden_views` = 'list,detail,create,edit'
WHERE `module_id` = 72
  AND `field_key` IN (
      'acquisition_source', 'structure_id', 'company_id', 'corrected_cost_invoice_id', 'contract_id',
      'supplier_bank_account_id', 'seller_iban', 'is_split_payment_p18a', 'ksef_subject_role', 'expected_xml_sha256'
  );

INSERT INTO `c_core_inventory_field_records`
(`module_id`, `field_key`, `label`, `uitype_id`, `is_mandatory`, `is_readonly`,
 `is_system`, `sort_order`, `picklist_id`, `status`, `special_access`, `created_by`, `owner`)
VALUES
(72, 'item_name', 'Purchased Item / Cost Description', 1001, 1, 0, 1, 10, NULL, 'active', 1, 1, 1),
(72, 'sku', 'Supplier SKU', 1001, 0, 0, 0, 15, NULL, 'active', 1, 1, 1),
(72, 'unit', 'Unit', 1001, 1, 0, 1, 20, NULL, 'active', 1, 1, 1),
(72, 'quantity', 'Quantity', 2002, 1, 0, 1, 30, NULL, 'active', 1, 1, 1),
(72, 'unit_price', 'Unit Net Price', 3001, 1, 0, 1, 40, NULL, 'active', 1, 1, 1),
(72, 'discount_percent', 'Discount %', 2002, 0, 0, 1, 50, NULL, 'active', 1, 1, 1),
(72, 'net_amount', 'Net Value', 3001, 1, 1, 1, 60, NULL, 'active', 1, 1, 1),
(72, 'tax_code', 'VAT Rate', 1001, 1, 0, 1, 70, NULL, 'active', 1, 1, 1),
(72, 'tax_amount', 'VAT Amount', 3001, 1, 1, 1, 80, NULL, 'active', 1, 1, 1),
(72, 'gross_amount', 'Gross Value', 3001, 1, 1, 1, 90, NULL, 'active', 1, 1, 1),
(72, 'cost_center_code', 'Cost Center / MPK', 1001, 0, 0, 0, 95, NULL, 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`      = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`);
