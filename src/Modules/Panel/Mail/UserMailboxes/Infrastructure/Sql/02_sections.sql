-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/UserMailboxes - Sections
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(5701, 57, 'basic', 'Basic Information', 'bi bi-envelope', 10, 1, 1, 1, 1, 1),
(5702, 57, 'system', 'System', 'bi bi-gear', 20, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;
