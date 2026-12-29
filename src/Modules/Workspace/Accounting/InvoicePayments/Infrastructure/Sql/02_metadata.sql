-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/InvoicePayments - Metadata (#74 CRM Payments)
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(388, 74, 'payment_direction', 'Payment Direction',
 'Cashflow direction: incoming receivable, outgoing payable, or refund', 1, 1, 1, 1),
(389, 74, 'payment_settlement_state', 'Settlement Allocation State',
 'Allocation completeness of payment across M:M linked fiscal documents', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `short_code`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(38801, 388, 'incoming', 'IN', 'Incoming Payment (Receivable)',
 10, 'success', 'bi bi-arrow-down-left-circle', 1, 1, 1, 1),
(38802, 388, 'outgoing', 'OUT', 'Outgoing Payout (Cost Payable)',
 20, 'warning', 'bi bi-arrow-up-right-circle', 0, 1, 1, 1),
(38803, 388, 'refund', 'RFD', 'Correction / Customer Refund', 30, 'info', 'bi bi-arrow-return-left', 0, 1, 1, 1),

(38901, 389, 'recorded', 'REC', 'Recorded (Unallocated)', 10, 'secondary', 'bi bi-clock', 1, 1, 1, 1),
(38902, 389, 'partially_allocated', 'PRT', 'Partially Allocated', 20, 'info', 'bi bi-pie-chart', 0, 1, 1, 1),
(38903, 389, 'allocated', 'ALC', 'Fully Allocated', 30, 'success', 'bi bi-check2-all', 0, 1, 1, 1),
(38904, 389, 'cancelled', 'CAN', 'Cancelled', 40, 'danger', 'bi bi-x-circle', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`);

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(7401, 74, 'basic', 'Payment Details & Counterparty', 'bi bi-cash-coin', 10, 1, 1, 1, 1, 1),
(7402, 74, 'allocations', 'Amounts & M:M Document Allocations', 'bi bi-link-45deg', 20, 0, 1, 1, 1, 1),
(7403, 74, 'ksef_bank', 'Bank Account, Split Payment (MPP) & IPKSeF', 'bi bi-bank2', 30, 0, 1, 1, 1, 1),
(7404, 74, 'system', 'System', 'bi bi-gear', 90, 0, 1, 1, 1, 1)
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
(74, 7401, 'payment_number', 'ipay.payment_number', 'Payment Number', 1005,
 1, 1, 1, 1, 0, 1, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '[auto]', '[auto]', 1, 1, 1),
(74, 7401, 'title', 'ipay.title', 'Transfer Title / Reference', 1001,
 1, 1, 1, 0, 0, 0, 15, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '', NULL, 1, 1, 1),
(74, 7401, 'payment_direction', 'ipay.payment_direction', 'Direction', 6001,
 1, 1, 1, 0, 0, 0, 20, 388, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'incoming', NULL, 1, 1, 1),
(74, 7401, 'settlement_state', 'ipay.settlement_state', 'Allocation Status', 6001,
 1, 1, 1, 0, 0, 1, 25, 389, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'recorded', NULL, 1, 1, 1),
(74, 7401, 'payment_date', 'ipay.payment_date', 'Payment Date', 4001,
 1, 1, 1, 0, 0, 0, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(74, 7401, 'payment_method_code', 'ipay.payment_method_code', 'Payment Method', 6001,
 1, 1, 1, 0, 0, 0, 35, 375, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '6', NULL, 1, 1, 1),
(74, 7401, 'payment_method_custom', 'ipay.payment_method_custom', 'Custom Payment Method Description', 1001,
 0, 0, 0, 0, 0, 0, 38, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(74, 7401, 'structure_id', 'ipay.structure_id', 'Organization Branch', 7001,
 1, 1, 0, 0, 0, 0, 40, NULL, 'system_structure', 't2_mod_structure_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(74, 7401, 'company_id', 'ipay.company_id', 'Customer Company', 7001,
 1, 1, 0, 0, 0, 0, 45, NULL, 'companies', 't2_mod_companies_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(74, 7401, 'contact_id', 'ipay.contact_id', 'Contact Person', 7001,
 1, 1, 0, 0, 0, 0, 50, NULL, 'contacts', 't2_mod_contacts_records', 'id', 'last_name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(74, 7401, 'supplier_id', 'ipay.supplier_id', 'Supplier (Payable)', 7001,
 1, 1, 0, 0, 0, 0, 55, NULL, 'suppliers', 't2_mod_suppliers_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

(74, 7402, 'amount', 'ipay.amount', 'Payment Amount', 3001,
 1, 1, 1, 0, 0, 0, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(74, 7402, 'currency', 'ipay.currency', 'Currency', 1001,
 1, 1, 1, 0, 0, 0, 15, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(74, 7402, 'exchange_rate', 'ipay.exchange_rate', 'Exchange Rate', 2002,
 1, 0, 0, 0, 0, 0, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1.000000', NULL, 1, 1, 1),
(74, 7402, 'allocated_amount', 'ipay.allocated_amount', 'Allocated Amount', 3001,
 1, 1, 0, 0, 0, 1, 25, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(74, 7402, 'unallocated_amount', 'ipay.unallocated_amount', 'Unallocated Balance', 3001,
 1, 1, 0, 0, 0, 1, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(74, 7402, 'sales_invoices', 'ipay.id', 'Allocated Sales Invoices', 7010,
 0, 1, 0, 0, 0, 1, 40, NULL, 'invoices', 't2_mod_invoices_records', 'id', 'invoice_number', NULL,
 '{"pivot_table":"t2_rel_invoices_payments_records","source_fk":"payment_id","target_fk":"invoice_id"}',
 NULL, NULL, NULL, 1, 1, 1),
(74, 7402, 'cost_invoices', 'ipay.id', 'Allocated Cost Invoices', 7010,
 0, 1, 0, 0, 0, 1, 45, NULL, 'cost_invoices', 't2_mod_cost_invoices_records', 'id', 'invoice_number', NULL,
 '{"pivot_table":"t2_rel_cost_invoices_payments_records","source_fk":"payment_id","target_fk":"cost_invoice_id"}',
 NULL, NULL, NULL, 1, 1, 1),
(74, 7402, 'proforma_invoices', 'ipay.id', 'Allocated Proformas', 7010,
 0, 1, 0, 0, 0, 1, 50, NULL, 'proforma_invoices', 't2_mod_proforma_invoices_records', 'id', 'proforma_number', NULL,
 '{"pivot_table":"t2_rel_proformas_payments_records","source_fk":"payment_id","target_fk":"proforma_id"}',
 NULL, NULL, NULL, 1, 1, 1),
(74, 7402, 'orders', 'ipay.id', 'Allocated Orders', 7010,
 0, 1, 0, 0, 0, 1, 55, NULL, 'orders', 't2_mod_orders_records', 'id', 'order_number', NULL,
 '{"pivot_table":"t2_rel_orders_payments_records","source_fk":"payment_id","target_fk":"order_id"}',
 NULL, NULL, NULL, 1, 1, 1),

(74, 7403, 'bank_account_id', 'ipay.bank_account_id', 'Own Bank Account', 7001,
 1, 1, 0, 0, 0, 0, 10, NULL, 'bank_accounts', 't2_mod_bank_accounts_records', 'id', 'account_label',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(74, 7403, 'counterparty_iban', 'ipay.counterparty_iban', 'Counterparty IBAN', 1001,
 0, 1, 0, 0, 0, 0, 15, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(74, 7403, 'bank_transaction_ref', 'ipay.bank_transaction_ref', 'Bank Statement Transaction ID', 1001,
 1, 1, 0, 0, 0, 0, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(74, 7403, 'is_split_payment_mpp', 'ipay.is_split_payment_mpp', 'Split Payment (MPP)', 5001,
 1, 1, 0, 0, 0, 0, 25, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(74, 7403, 'mpp_vat_amount', 'ipay.mpp_vat_amount', 'MPP Dedicated VAT Amount', 3001,
 1, 0, 0, 0, 0, 0, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL, 1, 1, 1),
(74, 7403, 'ksef_payment_id', 'ipay.ksef_payment_id', 'KSeF Payment Identifier (IPKSeF)', 1001,
 1, 1, 0, 0, 0, 0, 35, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(74, 7403, 'notes', 'ipay.notes', 'Settlement Notes', 1002,
 0, 0, 0, 0, 0, 0, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

(74, 7404, 'id', 'ipay.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(74, 7404, 'is_shared', 'ipay.is_shared', 'Shared', 5001,
 1, 1, 0, 0, 1, 0, 905, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(74, 7404, 'owner', 'ipay.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 910, NULL, 'users', 't2_mod_users_records', 'id', 'username',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(74, 7404, 'co_owners', 'ipay.co_owners', 'Co-owners', 7005,
 0, 1, 0, 0, 0, 0, 920, NULL, 'users', 't2_mod_users_records', 'id', 'username',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(74, 7404, 'created_by', 'ipay.created_by', 'Created By', 7004,
 1, 1, 0, 0, 1, 1, 930, NULL, 'users', 't2_mod_users_records', 'id', 'username',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(74, 7404, 'created_at', 'ipay.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 940, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(74, 7404, 'updated_at', 'ipay.updated_at', 'Updated At', 4002,
 1, 1, 1, 0, 1, 1, 950, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(74, 7404, 'special_access', 'ipay.special_access', 'Special Access', 6010,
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
WHERE `module_id` = 74
  AND `field_key` IN (
      'payment_number', 'settlement_state', 'allocated_amount', 'unallocated_amount',
      'sales_invoices', 'cost_invoices', 'proforma_invoices', 'orders'
  );

UPDATE `t1_core_field_records`
SET `hidden_views` = 'list,detail,create,edit'
WHERE `module_id` = 74
  AND `field_key` IN (
      'payment_method_custom', 'structure_id', 'contact_id', 'exchange_rate', 'counterparty_iban',
      'bank_transaction_ref', 'is_split_payment_mpp', 'mpp_vat_amount', 'ksef_payment_id'
  );

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(74, 'all', 'All Payments', 'bi bi-cash-coin',
 CONCAT('["payment_number","title","payment_direction","settlement_state","company_id",',
   '"amount","allocated_amount","unallocated_amount","currency","payment_date"]'),
 'payment_date', 'DESC', 15, 1, 1, 'public', NULL, 1, 1),
(74, 'unallocated', 'Unallocated / Overpayments', 'bi bi-pie-chart',
 CONCAT('["payment_number","title","payment_direction","company_id","amount",',
   '"unallocated_amount","currency","payment_date"]'),
 'payment_date', 'DESC', 15, 0, 1, 'public',
 '[{"field":"settlement_state","operator":"not_equals","value":"allocated"}]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `visible_fields` = VALUES(`visible_fields`);
