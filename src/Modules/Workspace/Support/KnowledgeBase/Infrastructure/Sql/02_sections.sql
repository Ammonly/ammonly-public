-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/KnowledgeBase - Sections (Module 101)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(10101, 101, 'basic_info', 'Article Metadata', 'bi bi-journal-bookmark', 10, 1, 1, 1, 1, 1),
(10102, 101, 'symptom_cause', 'Symptom & Root Cause', 'bi bi-bug', 20, 0, 1, 1, 1, 1),
(10103, 101, 'solution', 'Solution & Instructions', 'bi bi-check2-square', 30, 0, 1, 1, 1, 1),
(10104, 101, 'internal_notes', 'Internal Engineer Notes', 'bi bi-shield-lock', 40, 0, 1, 1, 1, 1),
(10105, 101, 'system_info', 'System Information', 'bi bi-gear', 90, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;
