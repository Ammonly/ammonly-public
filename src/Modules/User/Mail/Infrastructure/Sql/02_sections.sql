-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Mail - Sections (Modules 67, 57, 58)
-- ============================================================================

INSERT INTO `p_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(6701, 67, 'basic', 'Basic', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(6702, 67, 'relations', 'Business Relations', 'bi bi-diagram-3', 20, 0, 1, 1, 1, 1),
(6703, 67, 'system', 'System', 'bi bi-gear', 30, 0, 1, 1, 1, 1),

(5701, 57, 'basic', 'Basic', 'bi bi-envelope', 10, 1, 1, 1, 1, 1),
(5702, 57, 'system', 'System', 'bi bi-gear', 20, 0, 1, 1, 1, 1),

(5801, 58, 'basic', 'Basic', 'bi bi-file-earmark-text', 10, 1, 1, 1, 1, 1),
(5802, 58, 'system', 'System', 'bi bi-gear', 20, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;
