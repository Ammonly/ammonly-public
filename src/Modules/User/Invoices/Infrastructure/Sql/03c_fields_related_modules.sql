-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Invoices - Related Accounting & FA(3) Fields (#39, #96, #82, #69)
-- ============================================================================

INSERT INTO `p_core_field_records`
(`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
-- Module 39: Companies (FA(3) Podmiot2 / Podmiot3 & Relational Bank Account)
(39, 3901, 'tax_identifier_kind', 'cmp.tax_identifier_kind', 'Tax ID Kind (FA(3))', 6001,
 1, 1, 0, 0, 0, 0, 42, 383, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'nip', NULL, 1, 1, 1),
(39, 3901, 'eori_number', 'cmp.eori_number', 'EORI Number (NrEORI)', 1001,
 1, 1, 0, 0, 0, 0, 43, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(39, 3901, 'gln_number', 'cmp.gln_number', 'GS1 GLN Location Code', 1001,
 0, 1, 0, 0, 0, 0, 44, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(39, 3901, 'customer_code', 'cmp.customer_code', 'Customer Account Code (NrKlienta)', 1001,
 1, 1, 0, 0, 0, 0, 45, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(39, 3901, 'jst_flag', 'cmp.jst_flag', 'JST Subordinate Unit (FA(3))', 6001,
 1, 1, 0, 0, 0, 0, 46, 384, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '2', NULL, 1, 1, 1),
(39, 3901, 'vat_group_gv_flag', 'cmp.vat_group_gv_flag', 'VAT Group Member (GV)', 6001,
 1, 1, 0, 0, 0, 0, 47, 384, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '2', NULL, 1, 1, 1),
(39, 3901, 'is_related_party_tp', 'cmp.is_related_party_tp', 'Related Party Entity (TP)', 5001,
 1, 1, 0, 0, 0, 0, 48, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(39, 3901, 'default_bank_account_id', 'cmp.default_bank_account_id', 'Default Bank Account', 7001,
 1, 1, 0, 0, 0, 0, 49, NULL, 'bank_accounts', 'c_mod_bank_accounts_records', 'id', 'account_label',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

-- Module 96: Suppliers (FA(3) Tax ID Kind & Payout Bank Account)
(96, 9601, 'tax_identifier_kind', 'sup.tax_identifier_kind', 'Tax ID Kind (FA(3))', 6001,
 1, 1, 0, 0, 0, 0, 42, 383, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'nip', NULL, 1, 1, 1),
(96, 9601, 'eori_number', 'sup.eori_number', 'EORI Number (NrEORI)', 1001,
 1, 1, 0, 0, 0, 0, 43, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(96, 9601, 'is_related_party_tp', 'sup.is_related_party_tp', 'Related Party Entity (TP)', 5001,
 1, 1, 0, 0, 0, 0, 44, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(96, 9601, 'default_bank_account_id', 'sup.default_bank_account_id', 'Default Payout Bank Account', 7001,
 1, 1, 0, 0, 0, 0, 45, NULL, 'bank_accounts', 'c_mod_bank_accounts_records', 'id', 'account_label',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

-- Module 82: Organization Structure (FA(3) Podmiot1 Registries & Default Bank Account)
(82, 8201, 'full_legal_name', 'str.full_legal_name', 'Full Legal Registry Name (PelnaNazwa)', 1001,
 1, 1, 0, 0, 0, 0, 82, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(82, 8201, 'eu_vat_prefix', 'str.eu_vat_prefix', 'EU VAT Prefix (PrefiksPodatnika)', 1001,
 1, 1, 0, 0, 0, 0, 84, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'PL', 1, 1, 1),
(82, 8201, 'eori_number', 'str.eori_number', 'EORI Number (NrEORI)', 1001,
 1, 1, 0, 0, 0, 0, 86, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(82, 8201, 'ksef_internal_id', 'str.ksef_internal_id', 'KSeF Internal ID (IDWew)', 1001,
 1, 1, 0, 0, 0, 0, 88, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1234563218-00001', 1, 1, 1),
(82, 8201, 'default_bank_account_id', 'str.default_bank_account_id', 'Default Settlement Bank Account', 7001,
 1, 1, 0, 0, 0, 0, 90, NULL, 'bank_accounts', 'c_mod_bank_accounts_records', 'id', 'account_label',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

-- Module 69: Orders (M:M Linked Payments Badge)
(69, 6905, 'payments', 'ord.id', 'Linked Payments', 7010,
 0, 1, 0, 0, 0, 1, 95, NULL, 'invoice_payments', 'c_mod_invoice_payments_records', 'id', 'payment_number', NULL,
 '{"pivot_table":"c_rel_orders_payments_records","source_fk":"order_id","target_fk":"payment_id"}',
 NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`             = VALUES(`label`),
    `column_expression` = VALUES(`column_expression`),
    `uitype_id`         = VALUES(`uitype_id`),
    `section_id`        = VALUES(`section_id`),
    `picklist_id`       = VALUES(`picklist_id`),
    `sort_order`        = VALUES(`sort_order`);

UPDATE `p_core_field_records`
SET `hidden_views` = 'create,edit'
WHERE `module_id` = 69 AND `field_key` = 'payments';
