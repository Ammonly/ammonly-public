-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/PaymentMethods - Sections (Module 136)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(13601, 136, 'basic', 'Payment Method Basics', 'bi bi-credit-card-2-front', 10, 1, 1, 1, 1, 1),
(13602, 136, 'settlement', 'Fees, Limits & Bank Settlement', 'bi bi-bank', 20, 0, 1, 1, 1, 1),
(13603, 136, 'system', 'System Information', 'bi bi-gear', 30, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `name` = VALUES(`name`),
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;
