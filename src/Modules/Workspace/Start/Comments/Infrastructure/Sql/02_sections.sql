-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Comments (#85): Sections
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`, `is_active`, `is_system`, `created_by`,
 `owner`)
VALUES
(8501, 85, 'basic', 'Basic', 'bi bi-chat-left-text', 10, 1, 1, 1, 1, 1),
(8502, 85, 'relations', 'Business Relations', 'bi bi-diagram-3', 20, 0, 1, 1, 1, 1),
(8503, 85, 'system', 'System', 'bi bi-gear', 30, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_active` = 1;
