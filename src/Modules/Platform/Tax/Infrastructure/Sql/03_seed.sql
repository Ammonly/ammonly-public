-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/Tax - Baseline Tax Rates & Rules Seed
-- ============================================================================

INSERT INTO `c_mod_tax_rates_records` (
    `tax_code`, `tax_name`, `rate_percent`, `calculation_mode`,
    `tax_status`, `legal_exemption_note`, `fiscal_code`, `einvoice_rate_code`,
    `is_default`, `is_active`, `special_access`, `created_by`, `owner`
) VALUES
('VAT_23', 'VAT 23% (Standard)', 23.0000, 'exclusive', 'standard', NULL, 'P_13_1', '23', 1, 1, 1, 1, 1),
('VAT_8', 'VAT 8% (Reduced)', 8.0000, 'exclusive', 'standard', NULL, 'P_13_2', '8', 0, 1, 1, 1, 1),
('VAT_5', 'VAT 5% (Reduced Books & Food)', 5.0000, 'exclusive', 'standard', NULL, 'P_13_3', '5', 0, 1, 1, 1, 1),
('VAT_0', 'VAT 0% (Domestic 0% Supply)', 0.0000, 'exclusive', 'zero_rated', NULL, 'P_13_6_1', '0 KR', 0, 1, 1, 1, 1),
('VAT_0_WDT', 'VAT 0% (Intra-EU Supply WDT)', 0.0000, 'exclusive', 'zero_rated',
 'Intra-Community supply of goods (0% WDT)', 'P_13_6_2', '0 WDT', 0, 1, 1, 1, 1),
('VAT_0_EX', 'VAT 0% (Export of Goods EX)', 0.0000, 'exclusive', 'zero_rated',
 'Export of goods outside the EU (0% EX)', 'P_13_6_3', '0 EX', 0, 1, 1, 1, 1),
('VAT_ZW', 'VAT ZW (Tax Exempt)', 0.0000, 'exclusive', 'exempt',
 'Exempt pursuant to Art. 43 of the VAT Act', 'P_13_7', 'zw', 0, 1, 1, 1, 1),
('VAT_NP', 'VAT NP I (Out of Scope Outside Country)', 0.0000, 'exclusive', 'reverse_charge',
 'Supply of goods or services outside the country (np I)', 'P_13_8', 'np I', 0, 1, 1, 1, 1),
('VAT_NP_II', 'VAT NP II (EU Services Art. 100(1)(4))', 0.0000, 'exclusive', 'reverse_charge',
 'Intra-EU B2B services under Art. 100 sec. 1 item 4 (np II)', 'P_13_9', 'np II', 0, 1, 1, 1, 1),
('VAT_OO', 'VAT OO (Domestic Reverse Charge)', 0.0000, 'exclusive', 'reverse_charge',
 'Domestic reverse charge - tax payable by buyer (oo)', 'P_13_10', 'oo', 0, 1, 1, 1, 1),
('VAT_MARZA', 'VAT Margin (Margin Scheme)', 0.0000, 'margin', 'standard',
 'Special scheme - Margin procedure', 'P_13_11', NULL, 0, 1, 1, 1, 1),
('WHT_20', 'WHT 20% (Withholding Tax)', 20.0000, 'wht', 'standard',
 'Withholding tax deduction', 'WHT_20', NULL, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `tax_name`             = VALUES(`tax_name`),
    `rate_percent`         = VALUES(`rate_percent`),
    `calculation_mode`     = VALUES(`calculation_mode`),
    `tax_status`           = VALUES(`tax_status`),
    `legal_exemption_note` = VALUES(`legal_exemption_note`),
    `fiscal_code`          = VALUES(`fiscal_code`),
    `einvoice_rate_code`   = VALUES(`einvoice_rate_code`);

-- Default Determination Rules (uniquely keyed by uk_tax_rule_name)
INSERT INTO `c_mod_tax_rules_records` (
    `rule_name`, `priority`, `customer_type`, `geo_zone`, `item_type`,
    `target_tax_rate_id`, `is_active`, `special_access`, `created_by`, `owner`
)
SELECT 'Domestic Standard B2B/B2C', 100, 'all', 'domestic', 'all', `id`, 1, 1, 1, 1
FROM `c_mod_tax_rates_records` WHERE `tax_code` = 'VAT_23'
ON DUPLICATE KEY UPDATE
    `priority`           = VALUES(`priority`),
    `customer_type`      = VALUES(`customer_type`),
    `geo_zone`           = VALUES(`geo_zone`),
    `item_type`          = VALUES(`item_type`),
    `target_tax_rate_id` = VALUES(`target_tax_rate_id`);

INSERT INTO `c_mod_tax_rules_records` (
    `rule_name`, `priority`, `customer_type`, `geo_zone`, `item_type`,
    `target_tax_rate_id`, `is_active`, `special_access`, `created_by`, `owner`
)
SELECT 'EU B2B Services (Reverse Charge)', 50, 'b2b', 'eu_vat', 'service', `id`, 1, 1, 1, 1
FROM `c_mod_tax_rates_records` WHERE `tax_code` = 'VAT_NP_II'
ON DUPLICATE KEY UPDATE
    `priority`           = VALUES(`priority`),
    `customer_type`      = VALUES(`customer_type`),
    `geo_zone`           = VALUES(`geo_zone`),
    `item_type`          = VALUES(`item_type`),
    `target_tax_rate_id` = VALUES(`target_tax_rate_id`);

INSERT INTO `c_mod_tax_rules_records` (
    `rule_name`, `priority`, `customer_type`, `geo_zone`, `item_type`,
    `target_tax_rate_id`, `is_active`, `special_access`, `created_by`, `owner`
)
SELECT 'Export Goods (0% Tax)', 40, 'all', 'export_world', 'product', `id`, 1, 1, 1, 1
FROM `c_mod_tax_rates_records` WHERE `tax_code` = 'VAT_0_EX'
ON DUPLICATE KEY UPDATE
    `priority`           = VALUES(`priority`),
    `customer_type`      = VALUES(`customer_type`),
    `geo_zone`           = VALUES(`geo_zone`),
    `item_type`          = VALUES(`item_type`),
    `target_tax_rate_id` = VALUES(`target_tax_rate_id`);
