-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/Tax - Tax Rates & Groups Metadata
-- ============================================================================
-- Update: 19_tax_module_seed.sql
-- Description: Standard default tax rates, determination rules and menu entries
-- ============================================================================

INSERT INTO `c_mod_tax_rates_records` (
    `tax_code`, `tax_name`, `rate_percent`, `calculation_mode`,
    `tax_status`, `legal_exemption_note`, `fiscal_code`,
    `is_default`, `is_active`, `special_access`, `created_by`, `owner`
) VALUES
    ('VAT_23', 'VAT 23% (Standard)', 23.0000, 'exclusive', 'standard',
     NULL, 'P_13_1', 1, 1, 1, 1, 1),
    ('VAT_8', 'VAT 8% (Reduced)', 8.0000, 'exclusive', 'standard',
     NULL, 'P_13_2', 0, 1, 1, 1, 1),
    ('VAT_5', 'VAT 5% (Reduced Books & Food)', 5.0000, 'exclusive', 'standard',
     NULL, 'P_13_3', 0, 1, 1, 1, 1),
    ('VAT_0', 'VAT 0% (Export & Intra-EU)', 0.0000, 'exclusive', 'zero_rated',
     NULL, 'P_13_6_1', 0, 1, 1, 1, 1),
    ('VAT_ZW', 'VAT ZW (Tax Exempt)', 0.0000, 'exclusive', 'exempt',
     'Exempt pursuant to Art. 43 of the VAT Act', 'P_13_6_2', 0, 1, 1, 1, 1),
    ('VAT_NP', 'VAT NP (Reverse Charge / Out of Scope)', 0.0000, 'exclusive', 'reverse_charge',
     'Reverse charge - tax payable by recipient', 'P_13_6_3', 0, 1, 1, 1, 1),
    ('VAT_MARZA', 'VAT Margin (Margin Scheme)', 23.0000, 'margin', 'standard',
     'Special scheme - Margin procedure', 'P_106E_3', 0, 1, 1, 1, 1),
    ('WHT_20', 'WHT 20% (Withholding Tax)', 20.0000, 'wht', 'standard',
     'Withholding tax deduction', 'WHT_20', 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE 
    `tax_name` = VALUES(`tax_name`),
    `rate_percent` = VALUES(`rate_percent`),
    `calculation_mode` = VALUES(`calculation_mode`),
    `tax_status` = VALUES(`tax_status`);

-- Default Determination Rules
INSERT INTO `c_mod_tax_rules_records` (
    `rule_name`, `priority`, `customer_type`, `geo_zone`, `item_type`,
    `target_tax_rate_id`, `is_active`, `special_access`, `created_by`, `owner`
)
SELECT 'Domestic Standard B2B/B2C', 100, 'all', 'domestic', 'all', id, 1, 1, 1, 1
FROM `c_mod_tax_rates_records` WHERE `tax_code` = 'VAT_23'
ON DUPLICATE KEY UPDATE `rule_name` = VALUES(`rule_name`);

INSERT INTO `c_mod_tax_rules_records` (
    `rule_name`, `priority`, `customer_type`, `geo_zone`, `item_type`,
    `target_tax_rate_id`, `is_active`, `special_access`, `created_by`, `owner`
)
SELECT 'EU B2B Services (Reverse Charge)', 50, 'b2b', 'eu_vat', 'service', id, 1, 1, 1, 1
FROM `c_mod_tax_rates_records` WHERE `tax_code` = 'VAT_NP'
ON DUPLICATE KEY UPDATE `rule_name` = VALUES(`rule_name`);

INSERT INTO `c_mod_tax_rules_records` (
    `rule_name`, `priority`, `customer_type`, `geo_zone`, `item_type`,
    `target_tax_rate_id`, `is_active`, `special_access`, `created_by`, `owner`
)
SELECT 'Export Goods (0% Tax)', 40, 'all', 'export_world', 'product', id, 1, 1, 1, 1
FROM `c_mod_tax_rates_records` WHERE `tax_code` = 'VAT_0'
ON DUPLICATE KEY UPDATE `rule_name` = VALUES(`rule_name`);

-- Module Registration
INSERT INTO `p_core_module_records` (
    `id`, `type`, `name`, `tier_id`, `tier`, `system_key`, `is_panel_managed`, `label`, `route_url`,
    `api_endpoint`, `icon_class`, `version`, `is_active`, `has_list`, `has_grid`, `default_view`,
    `description`, `table_name`, `table_alias`, `primary_key`, `allowed_hosts`, `created_by`, `owner`
) VALUES (
    88, 'dynamic', 'taxes', 1, 'panel', 'platform.taxes', 1, 'Taxes & VAT', '/settings/taxes',
    '/htmx/tax/tab-rates', 'bi bi-receipt-cutoff', '1.0.0', 1, 0, 0, 'list',
    'Tax rates, multi-tax groups, determination rules and VAT settings',
    'p_mod_tax_rates_records', 'tx', 'id', '[1]', 1, 1
) ON DUPLICATE KEY UPDATE
    `type` = VALUES(`type`),
    `label` = VALUES(`label`),
    `route_url` = VALUES(`route_url`),
    `has_list` = VALUES(`has_list`),
    `has_grid` = VALUES(`has_grid`),
    `table_name` = VALUES(`table_name`),
    `allowed_hosts` = VALUES(`allowed_hosts`),
    `tier` = VALUES(`tier`),
    `tier_id` = VALUES(`tier_id`),
    `is_panel_managed` = VALUES(`is_panel_managed`),
    `is_active` = 1;

-- Seed Profile Permissions for Administrator
INSERT INTO `p_core_profile_modules` (
    `profile_id`, `module_name`, `can_view`, `can_create`, `can_edit`, `can_delete`
) VALUES (
    1, 'taxes', 1, 1, 1, 1
) ON DUPLICATE KEY UPDATE
    `can_view` = 1, `can_create` = 1, `can_edit` = 1, `can_delete` = 1;
