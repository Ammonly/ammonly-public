-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/Currencies - Baseline Currencies Seed
-- ============================================================================

INSERT INTO `t1_mod_currencies_records` (
    `code`, `name`, `symbol`, `exchange_rate`, `rate_table_no`,
    `effective_date`, `is_base`, `is_active`, `sort_order`
) VALUES
('EUR', 'Euro',          '€',   1.00000000, 'BASE', NULL, 1, 1, 10),
('USD', 'US Dollar',     '$',   0.92500000, NULL,   NULL, 0, 1, 20),
('GBP', 'British Pound', '£',   1.19000000, NULL,   NULL, 0, 1, 30),
('CHF', 'Swiss Franc',   'CHF', 1.06500000, NULL,   NULL, 0, 1, 40),
('PLN', 'Polish Zloty',  'PLN', 0.23200000, NULL,   NULL, 0, 1, 50)
ON DUPLICATE KEY UPDATE
    `name`       = VALUES(`name`),
    `symbol`     = VALUES(`symbol`),
    `sort_order` = VALUES(`sort_order`);

INSERT IGNORE INTO `t2_mod_currencies_records` (
    `code`, `name`, `symbol`, `exchange_rate`, `rate_table_no`,
    `effective_date`, `is_base`, `is_active`, `special_access`, `sort_order`, `created_by`, `owner`
) VALUES
('EUR', 'Euro',          '€',   1.00000000, 'BASE', NULL, 1, 1, 1, 10, 1, 1),
('USD', 'US Dollar',     '$',   0.92500000, NULL,   NULL, 0, 1, 1, 20, 1, 1),
('GBP', 'British Pound', '£',   1.19000000, NULL,   NULL, 0, 1, 1, 30, 1, 1),
('CHF', 'Swiss Franc',   'CHF', 1.06500000, NULL,   NULL, 0, 1, 1, 40, 1, 1),
('PLN', 'Polish Zloty',  'PLN', 0.23200000, NULL,   NULL, 0, 1, 1, 50, 1, 1);
