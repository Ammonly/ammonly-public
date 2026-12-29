-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Invoices - Slim Field Definitions (#70 CRM Sales Invoices)
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
-- Section 7001: Invoice & Dates
(70, 7001, 'invoice_number', 'inv.invoice_number', 'Invoice Number', 1005,
 1, 1, 0, 1, 0, 1, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '[auto]', '[auto]', 1, 1, 1),
(70, 7001, 'invoice_kind', 'inv.invoice_kind', 'Invoice Kind', 6001,
 1, 1, 1, 0, 0, 0, 15, 370, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'VAT', NULL, 1, 1, 1),
(70, 7001, 'invoice_status', 'inv.invoice_status', 'Invoice Status', 6001,
 1, 1, 0, 0, 0, 1, 20, 371, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'draft', NULL, 1, 1, 1),
(70, 7001, 'subject', 'inv.subject', 'Subject', 1001,
 1, 1, 0, 0, 0, 0, 25, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '', NULL, 1, 1, 1),
(70, 7001, 'issue_date', 'inv.issue_date', 'Issue Date', 4001,
 1, 1, 1, 0, 0, 0, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7001, 'sale_date', 'inv.sale_date', 'Sale Date', 4001,
 1, 1, 0, 0, 0, 0, 35, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7001, 'corrected_invoice_id', 'inv.corrected_invoice_id', 'Corrected Invoice', 7001,
 1, 1, 0, 0, 0, 0, 40, NULL, 'invoices', 't2_mod_invoices_records', 'id', 'invoice_number',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7001, 'correction_reason', 'inv.correction_reason', 'Correction Reason', 1001,
 0, 1, 0, 0, 0, 0, 45, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

-- Section 7002: Parties & Source Documents (UIType 7012 + Lineage)
(70, 7002, 'company_id', 'inv.company_id', 'Counterparties (Buyer / Recipient / Payer)', 7012,
 1, 1, 0, 0, 0, 0, 10, NULL, 'companies', 't2_mod_companies_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'structure_id', 'inv.structure_id', 'Issuing Entity (Seller)', 7001,
 1, 1, 0, 0, 0, 0, 15, NULL, 'system_structure', 't2_mod_structure_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'proforma_id', 'inv.proforma_id', 'Source Proforma', 7001,
 1, 1, 0, 0, 0, 0, 20, NULL, 'proforma_invoices', 't2_mod_proforma_invoices_records', 'id', 'proforma_number',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'order_id', 'inv.order_id', 'Source Order', 7001,
 1, 1, 0, 0, 0, 0, 25, NULL, 'orders', 't2_mod_orders_records', 'id', 'order_number',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'quote_id', 'inv.quote_id', 'Source Quote', 7001,
 1, 1, 0, 0, 0, 0, 30, NULL, 'quotes', 't2_mod_quotes_records', 'id', 'quote_number',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'contract_id', 'inv.contract_id', 'Related Contract', 7001,
 1, 1, 0, 0, 0, 0, 35, NULL, 'contracts', 't2_mod_contracts_records', 'id', 'contract_name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'project_id', 'inv.project_id', 'Related Project', 7001,
 1, 1, 0, 0, 0, 0, 40, NULL, 'projects', 't2_mod_projects_records', 'id', 'project_name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'ticket_id', 'inv.ticket_id', 'Related Ticket', 7001,
 1, 1, 0, 0, 0, 0, 42, NULL, 'tickets', 't2_mod_tickets_records', 'id', 'ticket_no',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'root_invoice_id', 'inv.root_invoice_id', 'Original Root Invoice', 7001,
 1, 1, 0, 0, 0, 1, 45, NULL, 'invoices', 't2_mod_invoices_records', 'id', 'invoice_number',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'settled_advances', 'inv.id', 'Settled Advance Invoices (ZAL)', 7010,
 0, 1, 0, 0, 0, 1, 48, NULL, 'invoices', 't2_mod_invoices_records', 'id', 'invoice_number', NULL,
 '{"pivot_table":"t2_rel_invoice_advances","source_fk":"settlement_invoice_id","target_fk":"advance_invoice_id"}',
 NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'footer_notes', 'inv.footer_notes', 'Invoice Footer Notes', 1002,
 0, 0, 0, 0, 0, 0, 50, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

-- Backing slots managed by UIType 7012 & FA(3) Background Engine (hidden from UI forms/detail)
(70, 7002, 'buyer_entity_type', 'inv.buyer_entity_type', 'Buyer Category', 6001,
 1, 1, 0, 0, 0, 0, 80, 372, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'company', NULL, 1, 1, 1),
(70, 7002, 'contact_id', 'inv.contact_id', 'Buyer Person (Named B2C)', 7001,
 1, 1, 0, 0, 0, 0, 81, NULL, 'contacts', 't2_mod_contacts_records', 'id', 'last_name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'recipient_company_id', 'inv.recipient_company_id', 'Recipient', 7001,
 1, 1, 0, 0, 0, 0, 82, NULL, 'companies', 't2_mod_companies_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'payer_company_id', 'inv.payer_company_id', 'Payer', 7001,
 1, 1, 0, 0, 0, 0, 83, NULL, 'companies', 't2_mod_companies_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'buyer_snapshot_json', 'inv.buyer_snapshot_json', 'Buyer Snapshot', 8002,
 0, 0, 0, 0, 0, 0, 84, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'recipient_snapshot_json', 'inv.recipient_snapshot_json', 'Recipient Snapshot', 8002,
 0, 0, 0, 0, 0, 0, 85, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'payer_snapshot_json', 'inv.payer_snapshot_json', 'Payer Snapshot', 8002,
 0, 0, 0, 0, 0, 0, 86, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'seller_snapshot_json', 'inv.seller_snapshot_json', 'Seller Snapshot', 8002,
 0, 0, 0, 0, 0, 1, 87, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7002, 'third_parties_json', 'inv.third_parties_json', 'Third Parties (Podmiot3)', 8002,
 0, 0, 0, 0, 0, 1, 88, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

-- Section 7005: Auto-Calculated Totals from Line Items (100% Read-Only)
(70, 7005, 'currency', 'inv.currency', 'Currency', 1001,
 1, 1, 0, 0, 0, 1, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7005, 'exchange_rate', 'inv.exchange_rate', 'Exchange Rate', 2002,
 1, 0, 0, 0, 0, 1, 15, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1.000000', NULL, 1, 1, 1),
(70, 7005, 'subtotal', 'inv.subtotal', 'Total Net', 3001,
 1, 1, 0, 0, 0, 1, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(70, 7005, 'discount_total', 'inv.discount_total', 'Total Discount', 3001,
 1, 0, 0, 0, 0, 1, 25, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(70, 7005, 'tax_total', 'inv.tax_total', 'Total VAT', 3001,
 1, 1, 0, 0, 0, 1, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(70, 7005, 'grand_total', 'inv.grand_total', 'Total Gross', 3001,
 1, 1, 0, 0, 0, 1, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(70, 7005, 'advance_deducted_gross', 'inv.advance_deducted_gross', 'Deducted Advances Gross', 3001,
 1, 0, 0, 0, 0, 1, 45, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),

-- Section 7007: Payment & KSeF
(70, 7007, 'payment_method_code', 'inv.payment_method_code', 'Payment Method', 6001,
 1, 1, 0, 0, 0, 0, 10, 375, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '6', NULL, 1, 1, 1),
(70, 7007, 'payment_due_date', 'inv.payment_due_date', 'Payment Due Date', 4001,
 1, 1, 0, 0, 0, 0, 15, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7007, 'seller_bank_account_id', 'inv.seller_bank_account_id', 'Seller Bank Account', 7001,
 1, 1, 0, 0, 0, 0, 20, NULL, 'bank_accounts', 't2_mod_bank_accounts_records', 'id', 'account_label',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7007, 'ksef_issue_mode', 'inv.ksef_issue_mode', 'KSeF Issue Mode', 6001,
 1, 1, 0, 0, 0, 0, 25, 377, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'outside_ksef', NULL, 1, 1, 1),
(70, 7007, 'payment_status', 'inv.payment_status', 'Payment Status', 6001,
 1, 1, 0, 0, 0, 0, 30, 374, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'unpaid', NULL, 1, 1, 1),
(70, 7007, 'paid_amount', 'inv.paid_amount', 'Paid Amount', 3001,
 1, 0, 0, 0, 0, 1, 35, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(70, 7007, 'remaining_amount', 'inv.remaining_amount', 'Remaining Balance', 3001,
 1, 1, 0, 0, 0, 1, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(70, 7007, 'paid_date', 'inv.paid_date', 'Payment Date', 4001,
 1, 1, 0, 0, 0, 0, 45, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7007, 'payments', 'inv.id', 'Allocated Payments', 7010,
 0, 1, 0, 0, 0, 1, 50, NULL, 'invoice_payments', 't2_mod_invoice_payments_records', 'id', 'payment_number', NULL,
 '{"pivot_table":"t2_rel_invoices_payments_records","source_fk":"invoice_id","target_fk":"payment_id"}',
 NULL, NULL, NULL, 1, 1, 1),
(70, 7007, 'ksef_sync_status', 'inv.ksef_sync_status', 'KSeF Status', 6001,
 1, 1, 0, 0, 0, 1, 55, 378, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'not_applicable', NULL, 1, 1, 1),
(70, 7007, 'ksef_number', 'inv.ksef_number', 'KSeF Number', 1001,
 1, 1, 0, 1, 0, 1, 60, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7007, 'ksef_accepted_at', 'inv.ksef_accepted_at', 'KSeF Acceptance Date', 4002,
 1, 1, 0, 0, 0, 1, 65, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

-- Background FA(3) Protocol & Derived Columns (persisted via hooks/engine, hidden from forms/detail)
(70, 7001, 'tax_regime_preset', 'inv.tax_regime_preset', 'Tax Regime Preset', 6001,
 1, 1, 0, 0, 0, 0, 90, 381, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'domestic', NULL, 1, 1, 1),
(70, 7001, 'issue_place', 'inv.issue_place', 'Place of Issue', 1001,
 1, 1, 0, 0, 0, 0, 91, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7001, 'sale_date_mode', 'inv.sale_date_mode', 'Sale Date Mode', 6001,
 1, 1, 0, 0, 0, 0, 92, 382, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'single_p6', NULL, 1, 1, 1),
(70, 7001, 'period_from', 'inv.period_from', 'Billing Period From', 4001,
 1, 1, 0, 0, 0, 0, 93, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7001, 'period_to', 'inv.period_to', 'Billing Period To', 4001,
 1, 1, 0, 0, 0, 0, 94, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7001, 'correction_type', 'inv.correction_type', 'Correction Effective Type', 2001,
 0, 1, 0, 0, 0, 0, 95, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7005, 'calculation_basis', 'inv.calculation_basis', 'Calculation Basis', 6001,
 1, 1, 0, 0, 0, 0, 90, 373, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'net', NULL, 1, 1, 1),
(70, 7005, 'currency_rate_date', 'inv.currency_rate_date', 'Exchange Rate Date', 4001,
 1, 0, 0, 0, 0, 0, 91, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7005, 'currency_table_no', 'inv.currency_table_no', 'Rate Table Number', 1001,
 0, 0, 0, 0, 0, 0, 92, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7005, 'tax_total_pln', 'inv.tax_total_pln', 'Total VAT in PLN', 3001,
 1, 0, 0, 0, 0, 1, 93, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(70, 7005, 'amount_before_correction_p15zk', 'inv.amount_before_correction_p15zk', 'Amount Before Correction', 3001,
 1, 0, 0, 0, 0, 1, 94, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7005, 'tax_buckets_json', 'inv.tax_buckets_json', 'VAT Rate Buckets', 8002,
 0, 0, 0, 0, 0, 1, 95, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7005, 'is_cash_method_p16', 'inv.is_cash_method_p16', 'Cash Accounting Method', 5001,
 1, 1, 0, 0, 0, 0, 96, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(70, 7005, 'is_self_billing_p17', 'inv.is_self_billing_p17', 'Self-Billing', 5001,
 1, 1, 0, 0, 0, 0, 97, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(70, 7005, 'is_reverse_charge_p18', 'inv.is_reverse_charge_p18', 'Reverse Charge', 5001,
 1, 1, 0, 0, 0, 0, 98, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(70, 7005, 'is_split_payment_p18a', 'inv.is_split_payment_p18a', 'Split Payment MPP', 5001,
 1, 1, 0, 0, 0, 0, 99, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(70, 7005, 'is_tax_exempt_p19', 'inv.is_tax_exempt_p19', 'VAT Exemption', 5001,
 1, 1, 0, 0, 0, 0, 100, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(70, 7005, 'tax_exemption_legal_basis', 'inv.tax_exemption_legal_basis', 'VAT Exemption Legal Basis', 1001,
 0, 0, 0, 0, 0, 0, 101, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7005, 'margin_procedure', 'inv.margin_procedure', 'Margin Scheme (PMarzy)', 6001,
 1, 1, 0, 0, 0, 0, 102, 376, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'none', NULL, 1, 1, 1),
(70, 7005, 'is_receipt_invoice_fp', 'inv.is_receipt_invoice_fp', 'Invoice to Fiscal Receipt (FP)', 5001,
 1, 1, 0, 0, 0, 0, 103, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(70, 7005, 'is_related_party_tp', 'inv.is_related_party_tp', 'Related Party Transaction (TP)', 5001,
 1, 1, 0, 0, 0, 0, 104, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(70, 7007, 'factor_bank_account_id', 'inv.factor_bank_account_id', 'Factor Bank Account', 7001,
 1, 1, 0, 0, 0, 0, 90, NULL, 'bank_accounts', 't2_mod_bank_accounts_records', 'id', 'account_label',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7007, 'bank_account_iban', 'inv.bank_account_iban', 'Bank Account IBAN', 1001,
 0, 1, 0, 0, 0, 0, 91, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7007, 'additional_descriptions_json', 'inv.additional_descriptions_json', 'Key-Value Notes', 8002,
 0, 0, 0, 0, 0, 0, 92, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7007, 'structured_attachment_json', 'inv.structured_attachment_json', 'Structured Attachment', 8002,
 0, 0, 0, 0, 0, 0, 93, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7007, 'ksef_session_ref', 'inv.ksef_session_ref', 'KSeF Session Reference', 1001,
 0, 1, 0, 0, 0, 1, 94, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7007, 'ksef_upo_ref', 'inv.ksef_upo_ref', 'UPO Reference Number', 1001,
 0, 1, 0, 0, 0, 1, 95, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7007, 'ksef_xml_sha256', 'inv.ksef_xml_sha256', 'FA(3) XML SHA-256 Digest', 1001,
 0, 0, 0, 0, 0, 1, 96, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7007, 'ksef_offline_deadline_at', 'inv.ksef_offline_deadline_at', 'Offline Upload Deadline', 4002,
 1, 1, 0, 0, 0, 1, 97, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

-- Section 7010: System
(70, 7010, 'id', 'inv.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7010, 'is_shared', 'inv.is_shared', 'Shared', 5001,
 1, 1, 0, 0, 1, 0, 905, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(70, 7010, 'is_immutable', 'inv.is_immutable', 'Immutable Fiscal Lock', 5001,
 1, 1, 0, 0, 1, 1, 908, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(70, 7010, 'owner', 'inv.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 910, NULL, 'users', 't2_mod_users_records', 'id', 'username',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7010, 'co_owners', 'inv.co_owners', 'Co-owners', 7005,
 0, 1, 0, 0, 0, 0, 920, NULL, 'users', 't2_mod_users_records', 'id', 'username',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(70, 7010, 'created_by', 'inv.created_by', 'Created By', 7004,
 1, 1, 0, 0, 1, 1, 930, NULL, 'users', 't2_mod_users_records', 'id', 'username',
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
    `is_sortable`       = VALUES(`is_sortable`),
    `is_filterable`     = VALUES(`is_filterable`),
    `is_mandatory`      = VALUES(`is_mandatory`),
    `is_readonly`       = VALUES(`is_readonly`),
    `default_value`     = VALUES(`default_value`),
    `placeholder`       = VALUES(`placeholder`),
    `section_id`        = VALUES(`section_id`),
    `picklist_id`       = VALUES(`picklist_id`),
    `sort_order`        = VALUES(`sort_order`);

UPDATE `t1_core_field_records`
SET `hidden_views` = NULL
WHERE `module_id` = 70
  AND `field_key` IN (
      'invoice_kind', 'subject', 'issue_date', 'sale_date', 'corrected_invoice_id', 'correction_reason',
      'company_id', 'structure_id', 'proforma_id', 'order_id', 'footer_notes',
      'payment_method_code', 'payment_due_date', 'seller_bank_account_id', 'ksef_issue_mode'
  );

UPDATE `t1_core_field_records`
SET `hidden_views` = 'create,edit'
WHERE `module_id` = 70
  AND `field_key` IN (
      'invoice_number', 'invoice_status', 'quote_id', 'contract_id', 'project_id', 'ticket_id',
      'root_invoice_id', 'settled_advances', 'currency', 'exchange_rate', 'subtotal', 'discount_total',
      'tax_total', 'grand_total', 'advance_deducted_gross', 'payment_status', 'paid_amount',
      'remaining_amount', 'paid_date', 'payments', 'ksef_sync_status', 'ksef_number', 'ksef_accepted_at'
  );

UPDATE `t1_core_field_records`
SET `hidden_views` = 'list,detail,create,edit'
WHERE `module_id` = 70
  AND `field_key` IN (
      'buyer_entity_type', 'contact_id', 'recipient_company_id', 'payer_company_id',
      'buyer_snapshot_json', 'recipient_snapshot_json', 'payer_snapshot_json',
      'seller_snapshot_json', 'third_parties_json', 'tax_regime_preset', 'issue_place', 'sale_date_mode',
      'period_from', 'period_to', 'correction_type', 'calculation_basis', 'currency_rate_date',
      'currency_table_no', 'tax_total_pln', 'amount_before_correction_p15zk', 'tax_buckets_json',
      'is_cash_method_p16', 'is_self_billing_p17', 'is_reverse_charge_p18', 'is_split_payment_p18a',
      'is_tax_exempt_p19', 'tax_exemption_legal_basis', 'margin_procedure', 'is_receipt_invoice_fp',
      'is_related_party_tp', 'factor_bank_account_id', 'bank_account_iban', 'additional_descriptions_json',
      'structured_attachment_json', 'ksef_session_ref', 'ksef_upo_ref', 'ksef_xml_sha256',
      'ksef_offline_deadline_at', 'is_immutable'
  );

UPDATE `t1_core_field_records`
SET `is_editable_when_locked` = 1
WHERE `module_id` = 70
  AND `field_key` IN ('payment_status', 'paid_date', 'is_shared', 'owner', 'co_owners');

UPDATE `t1_core_field_records`
SET `is_editable_when_locked` = 0
WHERE `module_id` = 70
  AND `field_key` IN ('paid_amount', 'remaining_amount');

DELETE FROM `t1_core_field_dependencies`
WHERE `module_id` = 70 AND `source_field` = 'invoice_kind'
  AND `target_field` IN ('corrected_invoice_id', 'correction_reason');

INSERT INTO `t1_core_field_dependencies`
(`module_id`, `module_name`, `source_field`, `operator`, `expected_value`, `source_value`,
 `target_field`, `action`, `is_mandatory`, `is_active`, `special_access`)
VALUES
(70, 'invoices', 'invoice_kind', 'in', 'KOR,KOR_ZAL,KOR_ROZ', 'KOR,KOR_ZAL,KOR_ROZ',
 'corrected_invoice_id', 'show', 1, 1, 1),
(70, 'invoices', 'invoice_kind', 'in', 'KOR,KOR_ZAL,KOR_ROZ', 'KOR,KOR_ZAL,KOR_ROZ',
 'correction_reason', 'show', 1, 1, 1);

INSERT INTO `t2_core_line_item_field_records`
(`module_id`, `field_key`, `label`, `uitype_id`, `is_mandatory`, `is_readonly`,
 `is_system`, `sort_order`, `picklist_id`, `status`, `special_access`, `created_by`, `owner`)
VALUES
(70, 'item_name', 'Item Name', 1001, 1, 0, 1, 10, NULL, 'active', 1, 1, 1),
(70, 'sku', 'SKU', 1001, 0, 0, 0, 12, NULL, 'active', 1, 1, 1),
(70, 'pkwiu', 'PKWiU', 1001, 0, 0, 0, 15, NULL, 'active', 1, 1, 1),
(70, 'cn_code', 'CN', 1001, 0, 0, 0, 16, NULL, 'active', 1, 1, 1),
(70, 'gtu_code', 'GTU', 1001, 0, 0, 0, 18, NULL, 'active', 1, 1, 1),
(70, 'unit', 'Unit', 1001, 1, 0, 1, 20, NULL, 'active', 1, 1, 1),
(70, 'quantity', 'Qty', 2002, 1, 0, 1, 30, NULL, 'active', 1, 1, 1),
(70, 'unit_price', 'Unit Price', 3001, 1, 0, 1, 40, NULL, 'active', 1, 1, 1),
(70, 'unit_price_gross', 'Unit Gross', 3001, 0, 0, 1, 45, NULL, 'active', 1, 1, 1),
(70, 'discount_percent', 'Discount %', 2002, 0, 0, 1, 50, NULL, 'active', 1, 1, 1),
(70, 'discount_amount', 'Discount', 3001, 0, 1, 1, 55, NULL, 'active', 1, 1, 1),
(70, 'net_amount', 'Net', 3001, 1, 1, 1, 60, NULL, 'active', 1, 1, 1),
(70, 'tax_code', 'VAT', 1001, 1, 0, 1, 70, NULL, 'active', 1, 1, 1),
(70, 'tax_amount', 'VAT Amount', 3001, 1, 1, 1, 80, NULL, 'active', 1, 1, 1),
(70, 'gross_amount', 'Gross', 3001, 1, 1, 1, 90, NULL, 'active', 1, 1, 1),
(70, 'is_mpp_annex15', 'Annex 15 MPP', 5001, 0, 0, 0, 95, NULL, 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`      = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`);
