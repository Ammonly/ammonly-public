-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Invoices - Field Definitions (#70 CRM Sales Invoices)
-- ============================================================================

INSERT INTO `p_core_field_records`
(`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
-- Section 7001: Header, Series & Workflow
(70, 7001, 'invoice_number', 'inv.invoice_number', 'Invoice Number', 1005,
 1, 1, 1, 1, 0, 1, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '[auto]', '[auto]', 1, 1, 1),
(70, 7001, 'subject', 'inv.subject', 'Subject', 1001,
 1, 1, 0, 0, 0, 0, 15, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '', NULL, 1, 1, 1),
(70, 7001, 'invoice_kind', 'inv.invoice_kind', 'Invoice Kind', 6001,
 1, 1, 1, 0, 0, 0, 20, 370, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'VAT', NULL, 1, 1, 1),
(70, 7001, 'invoice_status', 'inv.invoice_status', 'Invoice Status', 6001,
 1, 1, 1, 0, 0, 1, 30, 371, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'draft', NULL, 1, 1, 1),
(70, 7001, 'buyer_entity_type', 'inv.buyer_entity_type', 'Buyer Category', 6001,
 1, 1, 1, 0, 0, 0, 40, 372, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'company', NULL, 1, 1, 1),
(70, 7001, 'issue_date', 'inv.issue_date', 'Issue Date (P_1)', 4001,
 1, 1, 1, 0, 0, 0, 50, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7001, 'issue_place', 'inv.issue_place', 'Place of Issue (P_1M)', 1001,
 1, 1, 0, 0, 0, 0, 55, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7001, 'sale_date', 'inv.sale_date', 'Sale / Delivery Date (P_6)', 4001,
 1, 1, 0, 0, 0, 0, 60, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7001, 'period_from', 'inv.period_from', 'Billing Period From', 4001,
 1, 1, 0, 0, 0, 0, 65, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7001, 'period_to', 'inv.period_to', 'Billing Period To', 4001,
 1, 1, 0, 0, 0, 0, 70, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

-- Section 7002: Transaction Parties
(70, 7002, 'structure_id', 'inv.structure_id', 'Issuing Entity (Seller)', 7001,
 1, 1, 0, 0, 0, 0, 10, NULL, 'system_structure', 'c_mod_structure_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'company_id', 'inv.company_id', 'Buyer Company (B2B)', 7001,
 1, 1, 0, 0, 0, 0, 20, NULL, 'companies', 'c_mod_companies_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'contact_id', 'inv.contact_id', 'Buyer Person (Named B2C)', 7001,
 1, 1, 0, 0, 0, 0, 30, NULL, 'contacts', 'c_mod_contacts_records', 'id', 'last_name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'seller_snapshot_json', 'inv.seller_snapshot_json', 'Seller Snapshot (Podmiot1)', 8002,
 0, 0, 0, 0, 0, 1, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'buyer_snapshot_json', 'inv.buyer_snapshot_json', 'Buyer Snapshot (Podmiot2)', 8002,
 0, 0, 0, 0, 0, 1, 50, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'third_parties_json', 'inv.third_parties_json', 'Third Parties (Podmiot3)', 8002,
 0, 0, 0, 0, 0, 0, 60, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

-- Section 7003: Order Links, Advances & Corrections
(70, 7003, 'order_id', 'inv.order_id', 'Related Order', 7001,
 1, 1, 0, 0, 0, 0, 10, NULL, 'orders', 'c_mod_orders_records', 'id', 'order_number',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7003, 'contract_id', 'inv.contract_id', 'Related Contract', 7001,
 1, 1, 0, 0, 0, 0, 20, NULL, 'contracts', 'c_mod_contracts_records', 'id', 'contract_name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7003, 'corrected_invoice_id', 'inv.corrected_invoice_id', 'Corrected Invoice', 7001,
 1, 1, 0, 0, 0, 0, 30, NULL, 'invoices', 'c_mod_invoices_records', 'id', 'invoice_number',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7003, 'correction_reason', 'inv.correction_reason', 'Correction Reason', 1001,
 0, 1, 0, 0, 0, 0, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7003, 'correction_type', 'inv.correction_type', 'Correction Effective Type (1..3)', 2001,
 0, 1, 0, 0, 0, 0, 50, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

-- Section 7004: Currency & Calculation Mode
(70, 7004, 'calculation_basis', 'inv.calculation_basis', 'Calculation Basis', 6001,
 1, 1, 1, 0, 0, 0, 10, 373, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'net', NULL, 1, 1, 1),
(70, 7004, 'currency', 'inv.currency', 'Currency', 1001,
 1, 1, 1, 0, 0, 0, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'PLN', NULL, 1, 1, 1),
(70, 7004, 'exchange_rate', 'inv.exchange_rate', 'Exchange Rate', 2002,
 1, 0, 1, 0, 0, 0, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1.00000000', NULL, 1, 1, 1),
(70, 7004, 'currency_rate_date', 'inv.currency_rate_date', 'Exchange Rate Date', 4001,
 1, 0, 0, 0, 0, 0, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7004, 'currency_table_no', 'inv.currency_table_no', 'Rate Table Number', 1001,
 0, 0, 0, 0, 0, 0, 50, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

-- Section 7005: VAT Summary & Settlements
(70, 7005, 'subtotal', 'inv.subtotal', 'Total Net', 3001,
 1, 1, 1, 0, 0, 1, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(70, 7005, 'discount_total', 'inv.discount_total', 'Total Discount', 3001,
 1, 0, 0, 0, 0, 1, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(70, 7005, 'tax_total', 'inv.tax_total', 'Total VAT', 3001,
 1, 1, 1, 0, 0, 1, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(70, 7005, 'tax_total_pln', 'inv.tax_total_pln', 'Total VAT in PLN (P_14_*W)', 3001,
 1, 0, 0, 0, 0, 1, 35, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(70, 7005, 'grand_total', 'inv.grand_total', 'Total Gross (P_15)', 3001,
 1, 1, 1, 0, 0, 1, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(70, 7005, 'advance_deducted_gross', 'inv.advance_deducted_gross', 'Deducted Advances Gross', 3001,
 1, 0, 0, 0, 0, 1, 45, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(70, 7005, 'tax_buckets_json', 'inv.tax_buckets_json', 'VAT Rate Buckets (JSON)', 8002,
 0, 0, 0, 0, 0, 1, 50, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

-- Section 7006: Tax Annotations & Margin (FA(3) Adnotacje)
(70, 7006, 'is_cash_method_p16', 'inv.is_cash_method_p16', 'Cash Accounting Method (P_16)', 5001,
 1, 1, 0, 0, 0, 0, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(70, 7006, 'is_self_billing_p17', 'inv.is_self_billing_p17', 'Self-Billing (P_17)', 5001,
 1, 1, 0, 0, 0, 0, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(70, 7006, 'is_reverse_charge_p18', 'inv.is_reverse_charge_p18', 'Reverse Charge (P_18)', 5001,
 1, 1, 0, 0, 0, 0, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(70, 7006, 'is_split_payment_p18a', 'inv.is_split_payment_p18a', 'Split Payment MPP (P_18A)', 5001,
 1, 1, 0, 0, 0, 0, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(70, 7006, 'is_tax_exempt_p19', 'inv.is_tax_exempt_p19', 'VAT Exemption (P_19)', 5001,
 1, 1, 0, 0, 0, 0, 50, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(70, 7006, 'tax_exemption_legal_basis', 'inv.tax_exemption_legal_basis', 'VAT Exemption Legal Basis', 1001,
 0, 0, 0, 0, 0, 0, 55, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7006, 'margin_procedure', 'inv.margin_procedure', 'Margin Scheme (PMarzy)', 6001,
 1, 1, 1, 0, 0, 0, 60, 376, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'none', NULL, 1, 1, 1),

-- Section 7007: Payments & Bank Accounts
(70, 7007, 'payment_status', 'inv.payment_status', 'Payment Status', 6001,
 1, 1, 1, 0, 0, 0, 10, 374, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'unpaid', NULL, 1, 1, 1),
(70, 7007, 'payment_method_code', 'inv.payment_method_code', 'Payment Method', 6001,
 1, 1, 1, 0, 0, 0, 20, 375, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '6', NULL, 1, 1, 1),
(70, 7007, 'payment_due_date', 'inv.payment_due_date', 'Payment Due Date', 4001,
 1, 1, 0, 0, 0, 0, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7007, 'paid_date', 'inv.paid_date', 'Payment Date', 4001,
 1, 1, 0, 0, 0, 0, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7007, 'paid_amount', 'inv.paid_amount', 'Paid Amount', 3001,
 1, 0, 0, 0, 0, 0, 50, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(70, 7007, 'remaining_amount', 'inv.remaining_amount', 'Remaining Balance', 3001,
 1, 1, 0, 0, 0, 1, 60, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(70, 7007, 'bank_account_iban', 'inv.bank_account_iban', 'Bank Account IBAN', 1001,
 0, 1, 0, 0, 0, 0, 70, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

-- Section 7008: Footer, Registries & Attachments
(70, 7008, 'footer_notes', 'inv.footer_notes', 'Invoice Footer Notes', 1002,
 0, 0, 0, 0, 0, 0, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7008, 'additional_descriptions_json', 'inv.additional_descriptions_json', 'Key-Value Notes (JSON)', 8002,
 0, 0, 0, 0, 0, 0, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7008, 'structured_attachment_json', 'inv.structured_attachment_json', 'Structured Attachment (FA(3))', 8002,
 0, 0, 0, 0, 0, 0, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

-- Section 7009: KSeF 2.0, UPO & Invoice Visualization
(70, 7009, 'ksef_issue_mode', 'inv.ksef_issue_mode', 'KSeF Issue Mode', 6001,
 1, 1, 1, 0, 0, 0, 10, 377, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'outside_ksef', NULL, 1, 1, 1),
(70, 7009, 'ksef_sync_status', 'inv.ksef_sync_status', 'KSeF Status', 6001,
 1, 1, 1, 0, 0, 1, 20, 378, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'not_applicable', NULL, 1, 1, 1),
(70, 7009, 'ksef_number', 'inv.ksef_number', 'KSeF Number', 1001,
 1, 1, 0, 1, 0, 1, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7009, 'ksef_session_ref', 'inv.ksef_session_ref', 'KSeF Session Reference', 1001,
 0, 1, 0, 0, 0, 1, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7009, 'ksef_upo_ref', 'inv.ksef_upo_ref', 'UPO Reference Number', 1001,
 0, 1, 0, 0, 0, 1, 50, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7009, 'ksef_xml_sha256', 'inv.ksef_xml_sha256', 'FA(3) XML SHA-256 Digest', 1001,
 0, 0, 0, 0, 0, 1, 60, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7009, 'ksef_accepted_at', 'inv.ksef_accepted_at', 'KSeF Acceptance Date', 4002,
 1, 1, 0, 0, 0, 1, 70, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

-- Section 7010: System
(70, 7010, 'id', 'inv.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7010, 'is_shared', 'inv.is_shared', 'Shared', 5001,
 1, 1, 0, 0, 1, 0, 905, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(70, 7010, 'is_immutable', 'inv.is_immutable', 'Immutable Fiscal Lock', 5001,
 1, 1, 0, 0, 1, 1, 908, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(70, 7010, 'owner', 'inv.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 910, NULL, 'users', 'c_mod_users_records', 'id', 'username',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7010, 'co_owners', 'inv.co_owners', 'Co-owners', 7005,
 0, 1, 0, 0, 0, 0, 920, NULL, 'users', 'c_mod_users_records', 'id', 'username',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7010, 'created_by', 'inv.created_by', 'Created By', 7004,
 1, 1, 0, 0, 1, 1, 930, NULL, 'users', 'c_mod_users_records', 'id', 'username',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7010, 'created_at', 'inv.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 940, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7010, 'updated_at', 'inv.updated_at', 'Updated At', 4002,
 1, 1, 1, 0, 1, 1, 950, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7010, 'special_access', 'inv.special_access', 'Special Access', 6010,
 1, 1, 0, 0, 1, 1, 960, 80, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`             = VALUES(`label`),
    `column_expression` = VALUES(`column_expression`),
    `uitype_id`         = VALUES(`uitype_id`),
    `is_readonly`       = VALUES(`is_readonly`),
    `section_id`        = VALUES(`section_id`),
    `picklist_id`       = VALUES(`picklist_id`),
    `sort_order`        = VALUES(`sort_order`);

UPDATE `p_core_field_records`
SET `is_readonly` = 1
WHERE `module_id` = 70
  AND `field_key` = 'invoice_status';

UPDATE `p_core_field_records`
SET `is_editable_when_locked` = 1
WHERE `module_id` = 70
  AND `field_key` IN (
      'payment_status', 'paid_date', 'paid_amount', 'remaining_amount', 'is_shared', 'owner', 'co_owners'
  );

-- Seed Invoice Line Item Columns in c_core_inventory_field_records
INSERT INTO `c_core_inventory_field_records`
(`module_id`, `field_key`, `label`, `uitype_id`, `is_mandatory`, `is_readonly`,
 `is_system`, `sort_order`, `picklist_id`, `status`, `special_access`, `created_by`, `owner`)
VALUES
(70, 'item_name', 'Item Name (P_7)', 1001, 1, 0, 1, 10, NULL, 'active', 1, 1, 1),
(70, 'pkwiu', 'PKWiU', 1001, 0, 0, 0, 15, NULL, 'active', 1, 1, 1),
(70, 'gtu_code', 'GTU Code', 1001, 0, 0, 0, 18, NULL, 'active', 1, 1, 1),
(70, 'unit', 'Unit (P_8A)', 1001, 1, 0, 1, 20, NULL, 'active', 1, 1, 1),
(70, 'quantity', 'Quantity (P_8B)', 2002, 1, 0, 1, 30, NULL, 'active', 1, 1, 1),
(70, 'unit_price', 'Unit Net Price (P_9A)', 3001, 1, 0, 1, 40, NULL, 'active', 1, 1, 1),
(70, 'unit_price_gross', 'Unit Gross Price (P_9B)', 3001, 0, 0, 1, 45, NULL, 'active', 1, 1, 1),
(70, 'discount_percent', 'Discount %', 2002, 0, 0, 1, 50, NULL, 'active', 1, 1, 1),
(70, 'net_amount', 'Net Value (P_11)', 3001, 1, 1, 1, 60, NULL, 'active', 1, 1, 1),
(70, 'tax_code', 'VAT Rate (P_12)', 1001, 1, 0, 1, 70, NULL, 'active', 1, 1, 1),
(70, 'tax_amount', 'VAT Amount (P_11Vat)', 3001, 1, 1, 1, 80, NULL, 'active', 1, 1, 1),
(70, 'gross_amount', 'Gross Value (P_11A)', 3001, 1, 1, 1, 90, NULL, 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`      = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`);
