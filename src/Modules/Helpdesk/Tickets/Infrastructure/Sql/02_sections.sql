-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Tickets - Sections (Module 2050)
-- ============================================================================

INSERT INTO `p_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(20501, 2050, 'basic', 'Basic Information', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(20502, 2050, 'sla_time', 'Time & SLA', 'bi bi-clock-history', 20, 0, 1, 1, 1, 1),
(20503, 2050, 'resolution', 'Resolution', 'bi bi-card-text', 30, 0, 1, 1, 1, 1),
(20504, 2050, 'csat', 'Satisfaction Rating', 'bi bi-star', 40, 0, 1, 1, 1, 1),
(20505, 2050, 'system', 'System', 'bi bi-gear', 50, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;
