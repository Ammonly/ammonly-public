-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/Discount - Baseline Discounts Seed
-- ============================================================================

INSERT INTO `t2_mod_discounts_records` (
    `discount_code`, `discount_name`, `discount_type`, `discount_value`,
    `is_default`, `is_active`, `special_access`, `created_by`, `owner`
) VALUES
('RABAT_0', 'No Discount', 'percent', 0.00000, 1, 1, 1, 1, 1),
('RABAT_5', 'Standard 5% Discount', 'percent', 5.00000, 0, 1, 1, 1, 1),
('RABAT_10', 'Loyal Customer 10% Discount', 'percent', 10.00000, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE 
    `discount_name`  = VALUES(`discount_name`),
    `discount_type`  = VALUES(`discount_type`),
    `discount_value` = VALUES(`discount_value`);
