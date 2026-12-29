-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Tickets - Sections (Module 50)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(5001, 50, 'basic', 'Basic', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(5002, 50, 'sla_time', 'Time & SLA', 'bi bi-clock-history', 20, 0, 1, 1, 1, 1),
(5003, 50, 'resolution', 'Resolution & Details', 'bi bi-card-text', 30, 0, 1, 1, 1, 1),
(5004, 50, 'csat', 'Satisfaction Rating', 'bi bi-star', 40, 0, 1, 1, 1, 1),
(5005, 50, 'system', 'System', 'bi bi-gear', 50, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `is_active` = 1;
