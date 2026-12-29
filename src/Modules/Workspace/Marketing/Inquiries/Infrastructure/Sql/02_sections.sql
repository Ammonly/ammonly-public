-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Inquiries - Sections (Module 102)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(10201, 102, 'basic', 'Basic Information', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(10202, 102, 'requester', 'Customer & Context', 'bi bi-person-lines-fill', 20, 1, 1, 1, 1, 1),
(10203, 102, 'inquiry_content', 'Question & Public FAQ', 'bi bi-chat-left-text', 30, 1, 1, 1, 1, 1),
(10204, 102, 'sla', 'SLA & Resolution', 'bi bi-clock-history', 40, 0, 1, 1, 1, 1),
(10205, 102, 'system', 'System', 'bi bi-gear', 50, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `is_active` = 1;
