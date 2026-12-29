-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Filters - List (#11): Sections
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`, `is_active`, `is_system`, `created_by`,
 `owner`)
VALUES
(1101, 11, 'basic', 'Basic', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(1102, 11, 'description', 'Description', 'bi bi-card-text', 20, 0, 1, 1, 1, 1),
(1103, 11, 'system', 'System', 'bi bi-gear', 30, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_active` = 1;
