-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Modules (#1): Sections
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`, `is_active`, `is_system`, `created_by`,
 `owner`)
VALUES
(101, 1, 'basic_info', 'Basic Information', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(102, 1, 'views_config', 'Views & Capabilities', 'bi bi-layout-three-columns', 20, 0, 1, 1, 1, 1),
(103, 1, 'technical_info', 'Technical Parameters', 'bi bi-cpu', 30, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_active` = 1;
