-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/Tax - Baseline Tax Rates & Rules Seed
-- ============================================================================

INSERT INTO `c_mod_tax_rates_records` (
    `tax_code`, `tax_name`, `rate_percent`, `calculation_mode`,
    `tax_status`, `legal_exemption_note`, `fiscal_code`,
    `is_default`, `is_active`, `special_access`, `created_by`, `owner`
) VALUES
('VAT_23', 'VAT 23% (Standard)', 23.0000, 'exclusive', 'standard', NULL, 'P_13_1', 1, 1, 1, 1, 1),
('VAT_8', 'VAT 8% (Reduced)', 8.0000, 'exclusive', 'standard', NULL, 'P_13_2', 0, 1, 1, 1, 1),
('VAT_5', 'VAT 5% (Reduced Books & Food)', 5.0000, 'exclusive', 'standard', NULL, 'P_13_3', 0, 1, 1, 1, 1),
('VAT_0', 'VAT 0% (Export & Intra-EU)', 0.0000, 'exclusive', 'zero_rated', NULL, 'P_13_6_1', 0, 1, 1, 1, 1),
('VAT_ZW', 'VAT ZW (Tax Exempt)', 0.0000, 'exclusive', 'exempt',
 'Exempt pursuant to Art. 43 of the VAT Act', 'P_13_6_2', 0, 1, 1, 1, 1),
('VAT_NP', 'VAT NP (Reverse Charge / Out of Scope)', 0.0000, 'exclusive', 'reverse_charge',
 'Reverse charge - tax payable by recipient', 'P_13_6_3', 0, 1, 1, 1, 1),
('VAT_MARZA', 'VAT Margin (Margin Scheme)', 23.0000, 'margin', 'standard',
 'Special scheme - Margin procedure', 'P_106E_3', 0, 1, 1, 1, 1),
('WHT_20', 'WHT 20% (Withholding Tax)', 20.0000, 'wht', 'standard',
 'Withholding tax deduction', 'WHT_20', 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE 
    `tax_name`         = VALUES(`tax_name`),
    `rate_percent`     = VALUES(`rate_percent`),
    `calculation_mode` = VALUES(`calculation_mode`),
    `tax_status`        = VALUES(`tax_status`);
