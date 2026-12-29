-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Picklists (#19): Sections
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`, `is_active`, `is_system`, `created_by`,
 `owner`)
VALUES
(1901, 19, 'basic', 'Basic', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(1902, 19, 'description', 'Description', 'bi bi-card-text', 20, 0, 1, 1, 1, 1),
(1903, 19, 'system', 'System', 'bi bi-gear', 30, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_active` = 1;
