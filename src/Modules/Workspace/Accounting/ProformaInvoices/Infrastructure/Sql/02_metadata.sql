-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/ProformaInvoices - Metadata (#73 CRM Proforma Invoices)
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(387, 73, 'proforma_status', 'Proforma Status',
 'Commercial proforma lifecycle and conversion workflow', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `short_code`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(38701, 387, 'draft', 'DRF', 'Draft', 10, 'secondary', 'bi bi-pencil', 1, 1, 1, 1),
(38702, 387, 'sent', 'SNT', 'Sent to Client', 20, 'info', 'bi bi-send', 0, 1, 1, 1),
(38703, 387, 'accepted', 'ACC', 'Accepted / Awaiting Payment', 30, 'primary', 'bi bi-hourglass-split', 0, 1, 1, 1),
(38704, 387, 'converted', 'CNV', 'Converted to Fiscal Invoice', 40, 'success', 'bi bi-receipt-cutoff', 0, 1, 1, 1),
(38705, 387, 'expired', 'EXP', 'Expired', 50, 'warning', 'bi bi-calendar-x', 0, 1, 1, 1),
(38706, 387, 'cancelled', 'CAN', 'Cancelled', 60, 'danger', 'bi bi-x-circle', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`);

UPDATE `t1_core_picklist_value_records`
SET `stage_category` = CASE `value`
        WHEN 'converted' THEN 'won'
        WHEN 'cancelled' THEN 'cancelled'
        WHEN 'expired' THEN 'lost'
        ELSE 'open'
    END,
    `locks_record_edit` = CASE WHEN `value` IN ('converted', 'cancelled') THEN 1 ELSE 0 END,
    `lock_exempt_fields_json` = CASE
        WHEN `value` = 'converted' THEN '["payment_status","paid_amount","remaining_amount","is_shared","owner"]'
        ELSE NULL
    END
WHERE `picklist_id` = 387;

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(7301, 73, 'header', 'Header, Validity & Source Documents', 'bi bi-file-earmark-ruled', 10, 1, 1, 1, 1, 1),
(7302, 73, 'parties', 'Seller & Buyer Relations', 'bi bi-building', 20, 0, 1, 1, 1, 1),
(7303, 73, 'summary', 'Currency & Financial Totals', 'bi bi-calculator', 30, 0, 1, 1, 1, 1),
(7304, 73, 'payment', 'Payment Terms, Bank Account & Settlements', 'bi bi-bank2', 40, 0, 1, 1, 1, 1),
(7305, 73, 'system', 'System', 'bi bi-gear', 90, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;

INSERT INTO `t1_core_field_records`
(`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
(73, 7301, 'proforma_number', 'pro.proforma_number', 'Proforma Number', 1005,
 1, 1, 0, 1, 0, 1, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '[auto]', '[auto]', 1, 1, 1),
(73, 7301, 'subject', 'pro.subject', 'Subject', 1001,
 1, 1, 1, 0, 0, 0, 15, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '', NULL, 1, 1, 1),
(73, 7301, 'proforma_status', 'pro.proforma_status', 'Status', 6001,
 1, 1, 1, 0, 0, 0, 20, 387, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'draft', NULL, 1, 1, 1),
(73, 7301, 'buyer_entity_type', 'pro.buyer_entity_type', 'Buyer Category', 6001,
 1, 1, 0, 0, 0, 0, 25, 372, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'company', NULL, 1, 1, 1),
(73, 7301, 'issue_date', 'pro.issue_date', 'Issue Date', 4001,
 1, 1, 1, 0, 0, 0, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7301, 'valid_until', 'pro.valid_until', 'Valid Until', 4001,
 1, 1, 0, 0, 0, 0, 35, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7301, 'opportunity_id', 'pro.opportunity_id', 'Source Opportunity', 7001,
 1, 1, 0, 0, 0, 0, 40, NULL, 'opportunities', 't2_mod_opportunities_records', 'id', 'subject',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7301, 'quote_id', 'pro.quote_id', 'Source Quote', 7001,
 1, 1, 0, 0, 0, 0, 45, NULL, 'quotes', 't2_mod_quotes_records', 'id', 'quote_number',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7301, 'order_id', 'pro.order_id', 'Related Order', 7001,
 1, 1, 0, 0, 0, 0, 50, NULL, 'orders', 't2_mod_orders_records', 'id', 'order_number',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7301, 'contract_id', 'pro.contract_id', 'Related Contract', 7001,
 1, 1, 0, 0, 0, 0, 55, NULL, 'contracts', 't2_mod_contracts_records', 'id', 'contract_name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7301, 'project_id', 'pro.project_id', 'Related Project', 7001,
 1, 1, 0, 0, 0, 0, 60, NULL, 'projects', 't2_mod_projects_records', 'id', 'project_name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7301, 'converted_invoice_id', 'pro.converted_invoice_id', 'Generated Fiscal Invoice', 7001,
 1, 1, 0, 0, 0, 1, 65, NULL, 'invoices', 't2_mod_invoices_records', 'id', 'invoice_number',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

(73, 7302, 'structure_id', 'pro.structure_id', 'Issuing Entity (Seller)', 7001,
 1, 1, 0, 0, 0, 0, 10, NULL, 'system_structure', 't2_mod_structure_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7302, 'company_id', 'pro.company_id', 'Counterparties (Buyer / Recipient / Payer)', 7012,
 1, 1, 0, 0, 0, 0, 20, NULL, 'companies', 't2_mod_companies_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7302, 'contact_id', 'pro.contact_id', 'Buyer Contact Person', 7001,
 1, 1, 0, 0, 0, 0, 30, NULL, 'contacts', 't2_mod_contacts_records', 'id', 'last_name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7302, 'recipient_company_id', 'pro.recipient_company_id', 'Recipient', 7001,
 1, 1, 0, 0, 0, 0, 31, NULL, 'companies', 't2_mod_companies_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7302, 'payer_company_id', 'pro.payer_company_id', 'Payer', 7001,
 1, 1, 0, 0, 0, 0, 32, NULL, 'companies', 't2_mod_companies_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7302, 'buyer_snapshot_json', 'pro.buyer_snapshot_json', 'Buyer Snapshot', 8002,
 0, 0, 0, 0, 0, 0, 33, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7302, 'recipient_snapshot_json', 'pro.recipient_snapshot_json', 'Recipient Snapshot', 8002,
 0, 0, 0, 0, 0, 0, 34, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7302, 'payer_snapshot_json', 'pro.payer_snapshot_json', 'Payer Snapshot', 8002,
 0, 0, 0, 0, 0, 0, 35, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7302, 'seller_snapshot_json', 'pro.seller_snapshot_json', 'Seller Snapshot', 8002,
 0, 0, 0, 0, 0, 1, 36, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

(73, 7303, 'calculation_basis', 'pro.calculation_basis', 'Calculation Basis', 6001,
 1, 1, 0, 0, 0, 0, 10, 373, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'net', NULL, 1, 1, 1),
(73, 7303, 'currency', 'pro.currency', 'Currency', 1001,
 1, 1, 0, 0, 0, 1, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7303, 'exchange_rate', 'pro.exchange_rate', 'Exchange Rate', 2002,
 1, 0, 0, 0, 0, 1, 25, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1.000000', NULL, 1, 1, 1),
(73, 7303, 'subtotal', 'pro.subtotal', 'Total Net', 3001,
 1, 1, 0, 0, 0, 1, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(73, 7303, 'discount_total', 'pro.discount_total', 'Total Discount', 3001,
 1, 0, 0, 0, 0, 1, 35, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(73, 7303, 'tax_total', 'pro.tax_total', 'Total VAT', 3001,
 1, 1, 0, 0, 0, 1, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(73, 7303, 'grand_total', 'pro.grand_total', 'Total Gross', 3001,
 1, 1, 0, 0, 0, 1, 50, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),

(73, 7304, 'payment_status', 'pro.payment_status', 'Payment Status', 6001,
 1, 1, 0, 0, 0, 0, 10, 374, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'unpaid', NULL, 1, 1, 1),
(73, 7304, 'payment_method_code', 'pro.payment_method_code', 'Payment Method', 6001,
 1, 1, 0, 0, 0, 0, 15, 375, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '6', NULL, 1, 1, 1),
(73, 7304, 'payment_due_date', 'pro.payment_due_date', 'Payment Due Date', 4001,
 1, 1, 0, 0, 0, 0, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7304, 'seller_bank_account_id', 'pro.seller_bank_account_id', 'Seller Bank Account', 7001,
 1, 1, 0, 0, 0, 0, 25, NULL, 'bank_accounts', 't2_mod_bank_accounts_records', 'id', 'account_label',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7304, 'bank_account_iban', 'pro.bank_account_iban', 'Bank Account IBAN', 1001,
 0, 1, 0, 0, 0, 0, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7304, 'paid_amount', 'pro.paid_amount', 'Paid Amount', 3001,
 1, 0, 0, 0, 0, 1, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(73, 7304, 'remaining_amount', 'pro.remaining_amount', 'Remaining Balance', 3001,
 1, 1, 0, 0, 0, 1, 45, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(73, 7304, 'payments', 'pro.id', 'Linked Payments', 7010,
 0, 1, 0, 0, 0, 1, 50, NULL, 'invoice_payments', 't2_mod_invoice_payments_records', 'id', 'payment_number', NULL,
 '{"pivot_table":"t2_rel_proformas_payments_records","source_fk":"proforma_id","target_fk":"payment_id"}',
 NULL, NULL, NULL, 1, 1, 1),
(73, 7304, 'footer_notes', 'pro.footer_notes', 'Proforma Notes', 1002,
 0, 0, 0, 0, 0, 0, 60, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

(73, 7305, 'id', 'pro.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7305, 'is_shared', 'pro.is_shared', 'Shared', 5001,
 1, 1, 0, 0, 1, 0, 905, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(73, 7305, 'owner', 'pro.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 910, NULL, 'users', 't2_mod_users_records', 'id', 'username',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7305, 'co_owners', 'pro.co_owners', 'Co-owners', 7005,
 0, 1, 0, 0, 0, 0, 920, NULL, 'users', 't2_mod_users_records', 'id', 'username',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7305, 'created_by', 'pro.created_by', 'Created By', 7004,
 1, 1, 0, 0, 1, 1, 930, NULL, 'users', 't2_mod_users_records', 'id', 'username',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7305, 'created_at', 'pro.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 940, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7305, 'updated_at', 'pro.updated_at', 'Updated At', 4002,
 1, 1, 1, 0, 1, 1, 950, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(73, 7305, 'special_access', 'pro.special_access', 'Special Access', 6010,
 1, 1, 0, 0, 1, 1, 960, 80, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `column_expression` = VALUES(`column_expression`),
    `uitype_id` = VALUES(`uitype_id`),
    `is_mandatory` = VALUES(`is_mandatory`),
    `is_readonly` = VALUES(`is_readonly`),
    `section_id` = VALUES(`section_id`),
    `picklist_id` = VALUES(`picklist_id`),
    `sort_order` = VALUES(`sort_order`);

UPDATE `t1_core_field_records`
SET `hidden_views` = 'create,edit'
WHERE `module_id` = 73
  AND `field_key` IN (
      'proforma_number', 'converted_invoice_id', 'currency', 'exchange_rate', 'subtotal',
      'discount_total', 'tax_total', 'grand_total', 'payment_status', 'paid_amount', 'remaining_amount', 'payments'
  );

UPDATE `t1_core_field_records`
SET `hidden_views` = 'list,detail,create,edit'
WHERE `module_id` = 73
  AND `field_key` IN (
      'buyer_entity_type', 'contact_id', 'recipient_company_id', 'payer_company_id',
      'buyer_snapshot_json', 'recipient_snapshot_json', 'payer_snapshot_json', 'seller_snapshot_json',
      'calculation_basis', 'bank_account_iban', 'opportunity_id', 'contract_id', 'project_id', 'structure_id'
  );

INSERT INTO `t2_core_line_item_field_records`
(`module_id`, `field_key`, `label`, `uitype_id`, `is_mandatory`, `is_readonly`,
 `is_system`, `sort_order`, `picklist_id`, `status`, `special_access`, `created_by`, `owner`)
VALUES
(73, 'item_name', 'Item Name', 1001, 1, 0, 1, 10, NULL, 'active', 1, 1, 1),
(73, 'sku', 'SKU / Index', 1001, 0, 0, 0, 12, NULL, 'active', 1, 1, 1),
(73, 'pkwiu', 'PKWiU', 1001, 0, 0, 0, 15, NULL, 'active', 1, 1, 1),
(73, 'unit', 'Unit', 1001, 1, 0, 1, 20, NULL, 'active', 1, 1, 1),
(73, 'quantity', 'Quantity', 2002, 1, 0, 1, 30, NULL, 'active', 1, 1, 1),
(73, 'unit_price', 'Unit Net Price', 3001, 1, 0, 1, 40, NULL, 'active', 1, 1, 1),
(73, 'discount_percent', 'Discount %', 2002, 0, 0, 1, 50, NULL, 'active', 1, 1, 1),
(73, 'net_amount', 'Net Value', 3001, 1, 1, 1, 60, NULL, 'active', 1, 1, 1),
(73, 'tax_code', 'VAT Rate', 1001, 1, 0, 1, 70, NULL, 'active', 1, 1, 1),
(73, 'tax_amount', 'VAT Amount', 3001, 1, 1, 1, 80, NULL, 'active', 1, 1, 1),
(73, 'gross_amount', 'Gross Value', 3001, 1, 1, 1, 90, NULL, 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`);

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(73, 'all', 'All Proformas', 'bi bi-file-earmark-ruled',
 CONCAT('["proforma_number","subject","proforma_status","company_id","order_id",',
   '"grand_total","currency","payment_status","converted_invoice_id","issue_date"]'),
 'id', 'DESC', 15, 1, 1, 'public', NULL, 1, 1),
(73, 'awaiting_payment', 'Awaiting Payment', 'bi bi-hourglass-split',
 CONCAT('["proforma_number","subject","company_id","grand_total","remaining_amount",',
   '"currency","payment_due_date","issue_date"]'),
 'payment_due_date', 'ASC', 15, 0, 1, 'public',
 '[{"field":"payment_status","operator":"equals","value":"unpaid"}]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `visible_fields` = VALUES(`visible_fields`);
