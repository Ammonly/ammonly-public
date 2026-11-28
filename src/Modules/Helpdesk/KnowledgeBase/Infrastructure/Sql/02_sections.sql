-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: KnowledgeBase - Sections (Module 2101)
-- ============================================================================

INSERT INTO `p_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(21011, 2101, 'basic_info', 'Article Information', 'bi bi-journal-bookmark', 10, 1, 1, 1, 1, 1),
(21012, 2101, 'symptom_cause', 'Symptom & Cause', 'bi bi-bug', 20, 0, 1, 1, 1, 1),
(21013, 2101, 'solution', 'Solution & Instructions', 'bi bi-check2-square', 30, 0, 1, 1, 1, 1),
(21014, 2101, 'system_info', 'System Information', 'bi bi-gear', 90, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;
