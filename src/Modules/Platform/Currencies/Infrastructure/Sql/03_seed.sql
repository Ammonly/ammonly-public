-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/Currencies - Baseline Currencies Seed
-- ============================================================================

INSERT INTO `p_mod_currencies_records` (
    `code`, `name`, `symbol`, `exchange_rate`, `nbp_table_no`,
    `effective_date`, `is_base`, `is_active`, `sort_order`
) VALUES
('EUR', 'Euro',          '€',   1.000000, 'BASE',         CURDATE(), 1, 1, 10),
('USD', 'US Dollar',     '$',   0.925000, 'ECB/REF/2026', CURDATE(), 0, 1, 20),
('GBP', 'British Pound', '£',   1.190000, 'ECB/REF/2026', CURDATE(), 0, 1, 30),
('CHF', 'Swiss Franc',   'CHF', 1.065000, 'ECB/REF/2026', CURDATE(), 0, 1, 40),
('PLN', 'Polish Zloty',  'PLN', 0.232000, 'ECB/REF/2026', CURDATE(), 0, 1, 50)
ON DUPLICATE KEY UPDATE
    `name`       = VALUES(`name`),
    `symbol`     = VALUES(`symbol`),
    `sort_order` = VALUES(`sort_order`);
