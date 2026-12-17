-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Profile Shop: Baseline Taxes (#88), Currencies (#87) & Prefixes (#34)
-- ============================================================================

INSERT INTO `s_mod_tax_rates_records` (
  `id`, `tax_code`, `tax_name`, `rate_percent`, `calculation_mode`, `tax_status`,
  `legal_exemption_note`, `fiscal_code`, `einvoice_rate_code`, `is_default`,
  `is_active`, `special_access`, `created_by`, `owner`
) VALUES
  (1,  'VAT_23',    'Standard Domestic VAT 23%', 23.0000, 'exclusive', 'standard',
   NULL, 'P_13_1', '23', 1, 1, 1, 1, 1),
  (2,  'VAT_8',     'Reduced Domestic VAT 8%', 8.0000, 'exclusive', 'standard',
   NULL, 'P_13_2', '8', 0, 1, 1, 1, 1),
  (3,  'VAT_5',     'Super-Reduced Domestic VAT 5%', 5.0000, 'exclusive', 'standard',
   NULL, 'P_13_3', '5', 0, 1, 1, 1, 1),
  (4,  'VAT_0',     'Domestic Zero-Rated Supply 0%', 0.0000, 'exclusive', 'zero_rated',
   NULL, 'P_13_6_1', '0 KR', 0, 1, 1, 1, 1),
  (5,  'VAT_ZW',    'VAT Exempt Supply', 0.0000, 'exclusive', 'exempt',
   'Statutory VAT exemption', 'P_13_7', 'zw', 0, 1, 1, 1, 1),
  (6,  'VAT_NP',    'Out of Scope Supply Outside Country (np I)', 0.0000, 'exclusive', 'reverse_charge',
   'Reverse charge', 'P_13_8', 'np I', 0, 1, 1, 1, 1),
  (7,  'VAT_0_WDT', 'Intra-EU Supply of Goods 0% (WDT)', 0.0000, 'exclusive', 'zero_rated',
   'Intra-Community supply of goods (0% WDT)', 'P_13_6_2', '0 WDT', 0, 1, 1, 1, 1),
  (8,  'VAT_0_EX',  'Zero-Rated Export of Goods 0% (EX)', 0.0000, 'exclusive', 'zero_rated',
   'Export of goods (0% VAT)', 'P_13_6_3', '0 EX', 0, 1, 1, 1, 1),
  (9,  'VAT_NP_II', 'Intra-EU B2B Services Reverse Charge (np II)', 0.0000, 'exclusive', 'reverse_charge',
   'Intra-EU B2B services reverse charge (np II)', 'P_13_9', 'np II', 0, 1, 1, 1, 1),
  (10, 'OSS_AT', 'EU OSS Austria Standard VAT', 20.0000, 'exclusive', 'standard',
   'EU OSS VAT (AT)', 'OSS_AT', NULL, 0, 1, 1, 1, 1),
  (11, 'OSS_BE', 'EU OSS Belgium Standard VAT', 21.0000, 'exclusive', 'standard',
   'EU OSS VAT (BE)', 'OSS_BE', NULL, 0, 1, 1, 1, 1),
  (12, 'OSS_BG', 'EU OSS Bulgaria Standard VAT', 20.0000, 'exclusive', 'standard',
   'EU OSS VAT (BG)', 'OSS_BG', NULL, 0, 1, 1, 1, 1),
  (13, 'OSS_CY', 'EU OSS Cyprus Standard VAT', 19.0000, 'exclusive', 'standard',
   'EU OSS VAT (CY)', 'OSS_CY', NULL, 0, 1, 1, 1, 1),
  (14, 'OSS_CZ', 'EU OSS Czechia Standard VAT', 21.0000, 'exclusive', 'standard',
   'EU OSS VAT (CZ)', 'OSS_CZ', NULL, 0, 1, 1, 1, 1),
  (15, 'OSS_DE', 'EU OSS Germany Standard VAT', 19.0000, 'exclusive', 'standard',
   'EU OSS VAT (DE)', 'OSS_DE', NULL, 0, 1, 1, 1, 1),
  (16, 'OSS_DK', 'EU OSS Denmark Standard VAT', 25.0000, 'exclusive', 'standard',
   'EU OSS VAT (DK)', 'OSS_DK', NULL, 0, 1, 1, 1, 1),
  (17, 'OSS_EE', 'EU OSS Estonia Standard VAT', 22.0000, 'exclusive', 'standard',
   'EU OSS VAT (EE)', 'OSS_EE', NULL, 0, 1, 1, 1, 1),
  (18, 'OSS_EL', 'EU OSS Greece (EL) Standard VAT', 24.0000, 'exclusive', 'standard',
   'EU OSS VAT (EL)', 'OSS_EL', NULL, 0, 1, 1, 1, 1),
  (19, 'OSS_ES', 'EU OSS Spain Standard VAT', 21.0000, 'exclusive', 'standard',
   'EU OSS VAT (ES)', 'OSS_ES', NULL, 0, 1, 1, 1, 1),
  (20, 'OSS_FI', 'EU OSS Finland Standard VAT', 25.5000, 'exclusive', 'standard',
   'EU OSS VAT (FI)', 'OSS_FI', NULL, 0, 1, 1, 1, 1),
  (21, 'OSS_FR', 'EU OSS France Standard VAT', 20.0000, 'exclusive', 'standard',
   'EU OSS VAT (FR)', 'OSS_FR', NULL, 0, 1, 1, 1, 1),
  (22, 'OSS_GR', 'EU OSS Greece Standard VAT', 24.0000, 'exclusive', 'standard',
   'EU OSS VAT (GR)', 'OSS_GR', NULL, 0, 1, 1, 1, 1),
  (23, 'OSS_HR', 'EU OSS Croatia Standard VAT', 25.0000, 'exclusive', 'standard',
   'EU OSS VAT (HR)', 'OSS_HR', NULL, 0, 1, 1, 1, 1),
  (24, 'OSS_HU', 'EU OSS Hungary Standard VAT', 27.0000, 'exclusive', 'standard',
   'EU OSS VAT (HU)', 'OSS_HU', NULL, 0, 1, 1, 1, 1),
  (25, 'OSS_IE', 'EU OSS Ireland Standard VAT', 23.0000, 'exclusive', 'standard',
   'EU OSS VAT (IE)', 'OSS_IE', NULL, 0, 1, 1, 1, 1),
  (26, 'OSS_IT', 'EU OSS Italy Standard VAT', 22.0000, 'exclusive', 'standard',
   'EU OSS VAT (IT)', 'OSS_IT', NULL, 0, 1, 1, 1, 1),
  (27, 'OSS_LT', 'EU OSS Lithuania Standard VAT', 21.0000, 'exclusive', 'standard',
   'EU OSS VAT (LT)', 'OSS_LT', NULL, 0, 1, 1, 1, 1),
  (28, 'OSS_LU', 'EU OSS Luxembourg Standard VAT', 17.0000, 'exclusive', 'standard',
   'EU OSS VAT (LU)', 'OSS_LU', NULL, 0, 1, 1, 1, 1),
  (29, 'OSS_LV', 'EU OSS Latvia Standard VAT', 21.0000, 'exclusive', 'standard',
   'EU OSS VAT (LV)', 'OSS_LV', NULL, 0, 1, 1, 1, 1),
  (30, 'OSS_MT', 'EU OSS Malta Standard VAT', 18.0000, 'exclusive', 'standard',
   'EU OSS VAT (MT)', 'OSS_MT', NULL, 0, 1, 1, 1, 1),
  (31, 'OSS_NL', 'EU OSS Netherlands Standard VAT', 21.0000, 'exclusive', 'standard',
   'EU OSS VAT (NL)', 'OSS_NL', NULL, 0, 1, 1, 1, 1),
  (32, 'OSS_PL', 'EU OSS Poland Standard VAT', 23.0000, 'exclusive', 'standard',
   'EU OSS VAT (PL)', 'OSS_PL', NULL, 0, 1, 1, 1, 1),
  (33, 'OSS_PT', 'EU OSS Portugal Standard VAT', 23.0000, 'exclusive', 'standard',
   'EU OSS VAT (PT)', 'OSS_PT', NULL, 0, 1, 1, 1, 1),
  (34, 'OSS_RO', 'EU OSS Romania Standard VAT', 19.0000, 'exclusive', 'standard',
   'EU OSS VAT (RO)', 'OSS_RO', NULL, 0, 1, 1, 1, 1),
  (35, 'OSS_SE', 'EU OSS Sweden Standard VAT', 25.0000, 'exclusive', 'standard',
   'EU OSS VAT (SE)', 'OSS_SE', NULL, 0, 1, 1, 1, 1),
  (36, 'OSS_SI', 'EU OSS Slovenia Standard VAT', 22.0000, 'exclusive', 'standard',
   'EU OSS VAT (SI)', 'OSS_SI', NULL, 0, 1, 1, 1, 1),
  (37, 'OSS_SK', 'EU OSS Slovakia Standard VAT', 23.0000, 'exclusive', 'standard',
   'EU OSS VAT (SK)', 'OSS_SK', NULL, 0, 1, 1, 1, 1),
  (38, 'VAT_OO',    'Domestic Reverse Charge (oo)', 0.0000, 'exclusive', 'reverse_charge',
   'Domestic reverse charge - tax payable by buyer (oo)', 'P_13_10', 'oo', 0, 1, 1, 1, 1),
  (39, 'VAT_MARZA', 'Margin Scheme Supply', 0.0000, 'margin', 'standard',
   'Special scheme - Margin procedure', 'P_13_11', NULL, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
  `tax_name`             = VALUES(`tax_name`),
  `rate_percent`         = VALUES(`rate_percent`),
  `calculation_mode`     = VALUES(`calculation_mode`),
  `tax_status`           = VALUES(`tax_status`),
  `legal_exemption_note` = VALUES(`legal_exemption_note`),
  `fiscal_code`          = VALUES(`fiscal_code`),
  `einvoice_rate_code`   = VALUES(`einvoice_rate_code`);

INSERT INTO `s_mod_tax_rules_records` (
  `id`, `rule_name`, `priority`, `customer_type`, `geo_zone`, `item_type`,
  `target_tax_rate_id`, `is_active`, `special_access`, `created_by`, `owner`
) VALUES
  (1, 'Domestic Standard Supply',       10, 'all', 'domestic',     'all', 1, 1, 1, 1, 1),
  (2, 'Intra-EU B2B Reverse Charge',    10, 'b2b', 'eu_vat',       'all', 9, 1, 1, 1, 1),
  (3, 'Intra-EU B2C Consumer Default',  20, 'b2c', 'eu_consumer',  'all', 1, 1, 1, 1, 1),
  (4, 'Non-EU World Export Zero-Rated', 10, 'all', 'export_world', 'all', 8, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
  `priority`           = VALUES(`priority`),
  `customer_type`      = VALUES(`customer_type`),
  `geo_zone`           = VALUES(`geo_zone`),
  `item_type`          = VALUES(`item_type`),
  `target_tax_rate_id` = VALUES(`target_tax_rate_id`);

INSERT IGNORE INTO `s_mod_currencies_records` (
  `code`, `name`, `symbol`, `exchange_rate`, `rate_table_no`, `effective_date`,
  `is_base`, `is_active`, `special_access`, `sort_order`, `created_by`, `owner`
) VALUES
  ('EUR', 'Euro',          '€',   1.00000000, 'BASE', NULL, 1, 1, 1, 10, 1, 1),
  ('USD', 'US Dollar',     '$',   0.92500000, NULL,   NULL, 0, 1, 1, 20, 1, 1),
  ('GBP', 'British Pound', '£',   1.19000000, NULL,   NULL, 0, 1, 1, 30, 1, 1),
  ('CHF', 'Swiss Franc',   'CHF', 1.06500000, NULL,   NULL, 0, 1, 1, 40, 1, 1),
  ('PLN', 'Polish Zloty',  'PLN', 0.23200000, NULL,   NULL, 0, 1, 1, 50, 1, 1);

INSERT IGNORE INTO `s_core_prefix_records` (
  `module_id`, `field_id`, `name`, `prefix`, `postfix`, `pattern`,
  `leading_zeros`, `start_number`, `current_number`, `step`, `reset_frequency`,
  `is_active`, `status`, `description`, `special_access`, `created_by`, `owner`
) VALUES
  (123, 12301, 'Shop Orders', 'ORD', '', '{PREFIX}-{YYYY}-{NUMBER}',
   6, 1, 1, 1, 'yearly', 1, 'active', 'Storefront customer order numbers', 1, 1, 1),
  (124, 12401, 'Shop Carts', 'CRT', '', '{PREFIX}-{YYYY}-{NUMBER}',
   6, 1, 1, 1, 'yearly', 1, 'active', 'Storefront shopping cart identifiers', 1, 1, 1),
  (129, 12901, 'Shop Product Inquiries', 'INQ', '', '{PREFIX}-{YYYY}-{NUMBER}',
   5, 1, 1, 1, 'yearly', 1, 'active', 'Storefront product inquiry identifiers', 1, 1, 1),
  (137, 13701, 'Shop Consumer Returns', 'RET', '', '{PREFIX}-{YYYY}-{NUMBER}',
   5, 1, 1, 1, 'yearly', 1, 'active', 'Storefront consumer return identifiers', 1, 1, 1),
  (138, 13801, 'Shop RMA Complaints', 'RMA', '', '{PREFIX}-{YYYY}-{NUMBER}',
   5, 1, 1, 1, 'yearly', 1, 'active', 'Storefront defect complaint identifiers', 1, 1, 1),
  (139, 13901, 'Shop B2B RFQ Quotes', 'RFQ', '', '{PREFIX}-{YYYY}-{NUMBER}',
   5, 1, 1, 1, 'yearly', 1, 'active', 'Storefront B2B RFQ quote identifiers', 1, 1, 1),
  (140, 14001, 'Shop Digital Licenses', 'LIC', '', '{PREFIX}-{NUMBER}',
   6, 1, 1, 1, 'never', 1, 'active', 'Storefront digital license identifiers', 1, 1, 1),
  (142, 14201, 'Shop Support Tickets', 'TCK', '', '{PREFIX}-{YYYY}-{NUMBER}',
   5, 1, 1, 1, 'yearly', 1, 'active', 'Storefront customer support ticket identifiers', 1, 1, 1);
