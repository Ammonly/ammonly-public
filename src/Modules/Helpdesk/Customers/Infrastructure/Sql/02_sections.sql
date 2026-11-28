-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Helpdesk Users - Sections (Module 98)
-- ============================================================================

INSERT INTO `p_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(420, 98, 'basic', 'Basic Information', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`), `label` = VALUES(`label`), `is_active` = 1;
