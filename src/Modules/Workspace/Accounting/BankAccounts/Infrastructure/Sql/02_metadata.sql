-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/BankAccounts - Metadata (#110 CRM Bank Accounts)
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(390, 110, 'bank_account_owner_type', 'Bank Account Owner Type',
 'Account ownership classification: own organization, factor, customer, or supplier', 1, 1, 1, 1),
(391, 110, 'own_bank_account_type', 'FA(3) Own Bank Account Type',
 'Statutory FA(3) RachunekWlasnyBanku classification (0=standard corporate, 1..3=special)', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `short_code`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(39001, 390, 'own_organization', 'OWN', 'Own Organization Account (RachunekBankowy)',
 10, 'primary', 'bi bi-building-check', 1, 1, 1, 1),
(39002, 390, 'factor', 'FAC', 'Factor Collection Account (RachunekBankowyFaktora)',
 20, 'purple', 'bi bi-shield-check', 0, 1, 1, 1),
(39003, 390, 'customer', 'CUS', 'Customer Refund Account',
 30, 'teal', 'bi bi-person-lines-fill', 0, 1, 1, 1),
(39004, 390, 'supplier', 'SUP', 'Supplier Payout Account (White List Checked)',
 40, 'warning', 'bi bi-truck', 0, 1, 1, 1),

(39101, 391, '0', 'STD', 'Standard Corporate Settlement Account', 10, 'primary', 'bi bi-bank', 1, 1, 1, 1),
(39102, 391, '1', 'BNK1', 'Bank / SKOK Purchased Receivables Account (1)', 20, 'info', 'bi bi-bank2', 0, 1, 1, 1),
(39103, 391, '2', 'BNK2', 'Factoring Intermediary Bank Account (2)', 30, 'purple', 'bi bi-diagram-3', 0, 1, 1, 1),
(39104, 391, '3', 'BNK3', 'Internal Bank Economy Account (3)', 40, 'secondary', 'bi bi-safe', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`);

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(11001, 110, 'basic', 'IBAN, SWIFT & FA(3) Account Details', 'bi bi-bank2', 10, 1, 1, 1, 1, 1),
(11002, 110, 'relations', 'Linked Organization, Customer or Supplier', 'bi bi-building', 20, 0, 1, 1, 1, 1),
(11003, 110, 'verification', 'MF White List & Split Payment Verification', 'bi bi-patch-check', 30, 0, 1, 1, 1, 1),
(11004, 110, 'system', 'System', 'bi bi-gear', 90, 0, 1, 1, 1, 1)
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
(110, 11001, 'account_label', 'bnk.account_label', 'Account Name / Label', 1001,
 1, 1, 1, 0, 0, 0, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'e.g. Main PLN Operating', 1, 1, 1),
(110, 11001, 'owner_type', 'bnk.owner_type', 'Owner Type', 6001,
 1, 1, 1, 0, 0, 0, 15, 390, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'own_organization', NULL, 1, 1, 1),
(110, 11001, 'account_number_iban', 'bnk.account_number_iban', 'IBAN / Account Number (NrRB)', 1001,
 1, 1, 1, 0, 0, 0, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'PL61109010140000071219812874', 1, 1, 1),
(110, 11001, 'swift_bic', 'bnk.swift_bic', 'SWIFT / BIC', 1001,
 1, 1, 0, 0, 0, 0, 25, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'WBKPPLPP', 1, 1, 1),
(110, 11001, 'bank_name', 'bnk.bank_name', 'Bank Name (NazwaBanku)', 1001,
 1, 1, 0, 0, 0, 0, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(110, 11001, 'currency', 'bnk.currency', 'Account Currency', 1001,
 1, 1, 1, 0, 0, 0, 35, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(110, 11001, 'own_bank_account_type', 'bnk.own_bank_account_type', 'FA(3) Own Bank Type', 6001,
 1, 1, 0, 0, 0, 0, 40, 391, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(110, 11001, 'invoice_account_description', 'bnk.invoice_account_description', 'Invoice Description (OpisRachunku)',
 1001, 0, 0, 0, 0, 0, 0, 45, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(110, 11001, 'is_default', 'bnk.is_default', 'Default Account for Currency', 5001,
 1, 1, 0, 0, 0, 0, 50, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),

(110, 11002, 'structure_id', 'bnk.structure_id', 'Organization Branch', 7001,
 1, 1, 0, 0, 0, 0, 10, NULL, 'system_structure', 't2_mod_structure_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(110, 11002, 'company_id', 'bnk.company_id', 'Linked Company / Factor', 7001,
 1, 1, 0, 0, 0, 0, 20, NULL, 'companies', 't2_mod_companies_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(110, 11002, 'supplier_id', 'bnk.supplier_id', 'Linked Supplier', 7001,
 1, 1, 0, 0, 0, 0, 30, NULL, 'suppliers', 't2_mod_suppliers_records', 'id', 'name',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

(110, 11003, 'is_split_payment_ready', 'bnk.is_split_payment_ready', 'Supports Split Payment (MPP)', 5001,
 1, 1, 0, 0, 0, 0, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(110, 11003, 'whitelist_status', 'bnk.whitelist_status', 'MF White List Status', 1001,
 1, 1, 0, 0, 0, 1, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'not_checked', NULL, 1, 1, 1),
(110, 11003, 'whitelist_request_id', 'bnk.whitelist_request_id', 'MF Verification Request ID', 1001,
 0, 1, 0, 0, 0, 1, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(110, 11003, 'whitelist_checked_at', 'bnk.whitelist_checked_at', 'Last White List Check', 4002,
 1, 1, 0, 0, 0, 1, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(110, 11003, 'notes', 'bnk.notes', 'Notes', 1002,
 0, 0, 0, 0, 0, 0, 50, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

(110, 11004, 'id', 'bnk.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(110, 11004, 'is_shared', 'bnk.is_shared', 'Shared', 5001,
 1, 1, 0, 0, 1, 0, 905, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(110, 11004, 'owner', 'bnk.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 910, NULL, 'users', 't2_mod_users_records', 'id', 'username',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(110, 11004, 'co_owners', 'bnk.co_owners', 'Co-owners', 7005,
 0, 1, 0, 0, 0, 0, 920, NULL, 'users', 't2_mod_users_records', 'id', 'username',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(110, 11004, 'created_by', 'bnk.created_by', 'Created By', 7004,
 1, 1, 0, 0, 1, 1, 930, NULL, 'users', 't2_mod_users_records', 'id', 'username',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(110, 11004, 'created_at', 'bnk.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 940, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(110, 11004, 'updated_at', 'bnk.updated_at', 'Updated At', 4002,
 1, 1, 1, 0, 1, 1, 950, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(110, 11004, 'special_access', 'bnk.special_access', 'Special Access', 6010,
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
WHERE `module_id` = 110
  AND `field_key` IN ('whitelist_status', 'whitelist_checked_at');

UPDATE `t1_core_field_records`
SET `hidden_views` = 'list,detail,create,edit'
WHERE `module_id` = 110
  AND `field_key` IN (
      'own_bank_account_type', 'invoice_account_description', 'structure_id',
      'is_split_payment_ready', 'whitelist_request_id'
  );

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(110, 'all', 'All Bank Accounts', 'bi bi-bank2',
 CONCAT('["account_label","owner_type","account_number_iban","swift_bic","bank_name",',
   '"currency","is_default","whitelist_status"]'),
 'is_default', 'DESC', 15, 1, 1, 'public', NULL, 1, 1),
(110, 'own_accounts', 'Own Organization Accounts', 'bi bi-building-check',
 CONCAT('["account_label","structure_id","account_number_iban","swift_bic","bank_name",',
   '"currency","is_default"]'),
 'is_default', 'DESC', 15, 0, 1, 'public',
 '[{"field":"owner_type","operator":"equals","value":"own_organization"}]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `visible_fields` = VALUES(`visible_fields`);
