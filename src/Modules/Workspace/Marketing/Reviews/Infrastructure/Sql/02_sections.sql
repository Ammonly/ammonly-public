-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Reviews - Sections (Module 104)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(10401, 104, 'basic', 'Basic Information', 'bi bi-star-half', 10, 1, 1, 1, 1, 1),
(10402, 104, 'context', 'Customer & Order Context', 'bi bi-person-lines-fill', 20, 1, 1, 1, 1, 1),
(10403, 104, 'review_content', 'Review Content & Seller Reply', 'bi bi-chat-quote', 30, 1, 1, 1, 1, 1),
(10404, 104, 'system', 'System', 'bi bi-gear', 40, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `is_active` = 1;
