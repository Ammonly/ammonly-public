-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_field_records`
(`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
(72, 7201, 'internal_number', 'cinv.internal_number', 'Internal Number', 1005,
 1, 1, 1, 1, 0, 1, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '[auto]', '[auto]', 1, 1, 1),
(72, 7201, 'invoice_number', 'cinv.invoice_number', 'Supplier Invoice Number', 1001,
 1, 1, 1, 0, 0, 0, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'invoice_kind', 'cinv.invoice_kind', 'Invoice Kind', 6001,
 1, 1, 1, 0, 0, 0, 30, 370, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'VAT', NULL, 1, 1, 1),
(72, 7201, 'invoice_status', 'cinv.invoice_status', 'Approval Status', 6001,
 1, 1, 1, 0, 0, 0, 40, 371, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'verification', NULL, 1, 1, 1),
(72, 7201, 'acquisition_source', 'cinv.acquisition_source', 'Acquisition Source', 6001,
 1, 1, 0, 0, 0, 1, 45, 385, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'manual_upload', NULL, 1, 1, 1),
(72, 7201, 'seller_nip', 'cinv.seller_nip', 'Supplier Tax ID (NIP)', 1001,
 1, 1, 1, 0, 0, 0, 50, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'seller_name', 'cinv.seller_name', 'Supplier Name', 1001,
 1, 1, 1, 0, 0, 0, 60, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'structure_id', 'cinv.structure_id', 'Receiving Organization Branch', 7001,
 1, 1, 0, 0, 0, 0, 65, NULL, 'system_structure', 't2_mod_structure_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'supplier_id', 'cinv.supplier_id', 'Linked Supplier', 7001,
 1, 1, 0, 0, 0, 0, 70, NULL, 'suppliers', 't2_mod_suppliers_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'company_id', 'cinv.company_id', 'Linked Company', 7001,
 1, 1, 0, 0, 0, 0, 75, NULL, 'companies', 't2_mod_companies_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'corrected_cost_invoice_id', 'cinv.corrected_cost_invoice_id', 'Corrected Cost Invoice', 7001,
 1, 1, 0, 0, 0, 0, 77, NULL, 'cost_invoices', 't2_mod_cost_invoices_records', 'id', 'invoice_number',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'project_id', 'cinv.project_id', 'Cost Project Allocation', 7001,
 1, 1, 0, 0, 0, 0, 78, NULL, 'projects', 't2_mod_projects_records', 'id', 'project_name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'contract_id', 'cinv.contract_id', 'Related Contract', 7001,
 1, 1, 0, 0, 0, 0, 79, NULL, 'contracts', 't2_mod_contracts_records', 'id', 'contract_name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'issue_date', 'cinv.issue_date', 'Issue Date', 4001,
 1, 1, 1, 0, 0, 0, 80, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'sale_date', 'cinv.sale_date', 'Sale Date', 4001,
 1, 1, 0, 0, 0, 0, 85, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7201, 'cost_category', 'cinv.cost_category', 'Accounting Cost Category', 1001,
 1, 1, 0, 0, 0, 0, 90, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7202, 'currency', 'cinv.currency', 'Currency', 1001,
 1, 1, 0, 0, 0, 0, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7202, 'exchange_rate', 'cinv.exchange_rate', 'Exchange Rate', 2002,
 1, 0, 0, 0, 0, 0, 15, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1.000000', NULL, 1, 1, 1),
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
(72, 7202, 'allocated_cost_net', 'cinv.allocated_cost_net', 'Allocated Cost Net', 3001,
 1, 1, 0, 0, 1, 1, 52, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(72, 7202, 'unallocated_cost_net', 'cinv.unallocated_cost_net', 'Unallocated Cost Net', 3001,
 1, 1, 0, 0, 1, 1, 54, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(72, 7202, 'cost_allocation_status', 'cinv.cost_allocation_status', 'Order Cost Allocation', 6001,
 1, 1, 0, 0, 1, 1, 56, 424, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'unsettled', NULL, 1, 1, 1),
(72, 7202, 'payment_status', 'cinv.payment_status', 'Payment Status', 6001,
 1, 1, 0, 0, 0, 0, 50, 374, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'unpaid', NULL, 1, 1, 1),
(72, 7202, 'payment_due_date', 'cinv.payment_due_date', 'Payment Due Date', 4001,
 1, 1, 0, 0, 0, 0, 60, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7202, 'supplier_bank_account_id', 'cinv.supplier_bank_account_id', 'Supplier Bank Account', 7001,
 1, 1, 0, 0, 0, 0, 65, NULL, 'bank_accounts', 't2_mod_bank_accounts_records', 'id', 'account_label',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7202, 'seller_iban', 'cinv.seller_iban', 'Supplier IBAN', 1001,
 0, 1, 0, 0, 0, 0, 70, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7202, 'is_split_payment_p18a', 'cinv.is_split_payment_p18a', 'Split Payment MPP', 5001,
 1, 1, 0, 0, 0, 0, 80, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(72, 7202, 'payments', 'cinv.id', 'Allocated Outgoing Payments', 7010,
 0, 1, 0, 0, 0, 1, 85, NULL, 'invoice_payments', 't2_mod_invoice_payments_records', 'id', 'payment_number', NULL,
 '{"pivot_table":"t2_rel_cost_invoices_payments_records","source_fk":"cost_invoice_id","target_fk":"payment_id"}',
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
 1, 1, 0, 0, 0, 0, 25, NULL, 'documents', 't2_mod_documents_records', 'id', 'document_name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7203, 'description', 'cinv.description', 'Accounting Notes', 1002,
 0, 0, 0, 0, 0, 0, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7204, 'id', 'cinv.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7204, 'is_shared', 'cinv.is_shared', 'Shared', 5001,
 1, 1, 0, 0, 1, 0, 905, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(72, 7204, 'owner', 'cinv.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 910, NULL, 'users', 't2_mod_users_records', 'id', 'username',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7204, 'co_owners', 'cinv.co_owners', 'Co-owners', 7005,
 0, 1, 0, 0, 0, 0, 920, NULL, 'users', 't2_mod_users_records', 'id', 'username',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7204, 'created_by', 'cinv.created_by', 'Created By', 7004,
 1, 1, 0, 0, 1, 1, 930, NULL, 'users', 't2_mod_users_records', 'id', 'username',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7204, 'created_at', 'cinv.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 940, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(72, 7204, 'special_access', 'cinv.special_access', 'Special Access', 6010,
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

UPDATE `t1_core_field_records`
SET `hidden_views` = NULL
WHERE `module_id` = 72
  AND `field_key` IN ('currency', 'exchange_rate');

UPDATE `t1_core_field_records`
SET `hidden_views` = 'create,edit'
WHERE `module_id` = 72
  AND `field_key` IN (
      'internal_number', 'acquisition_source', 'subtotal', 'tax_total', 'grand_total',
      'paid_amount', 'remaining_amount', 'payment_status', 'payments',
      'allocated_cost_net', 'unallocated_cost_net', 'cost_allocation_status',
      'ksef_number', 'ksef_subject_role', 'received_at'
  );

UPDATE `t1_core_field_records`
SET `hidden_views` = 'list'
WHERE `module_id` = 72
  AND `field_key` IN (
      'supplier_bank_account_id', 'seller_iban', 'is_split_payment_p18a'
  );

UPDATE `t1_core_field_records`
SET `hidden_views` = 'list,detail,create,edit'
WHERE `module_id` = 72
  AND `field_key` IN (
      'structure_id', 'company_id', 'corrected_cost_invoice_id', 'contract_id', 'expected_xml_sha256'
  );

INSERT INTO `t2_core_line_item_field_records`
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
