-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Relations M:M (#27): Sections
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`, `is_active`, `is_system`, `created_by`,
 `owner`)
VALUES
(2701, 27, 'basic', 'Basic', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(2702, 27, 'description', 'Description', 'bi bi-card-text', 20, 0, 1, 1, 1, 1),
(2703, 27, 'system', 'System', 'bi bi-gear', 30, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_active` = 1;
