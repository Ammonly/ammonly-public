-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/User - Sections (Module 16)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(1601, 16, 'basic', 'Basic', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(1602, 16, 'regional', 'Regional Settings', 'bi bi-clock-history', 20, 0, 1, 1, 1, 1),
(1603, 16, 'system', 'System', 'bi bi-gear', 30, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;
