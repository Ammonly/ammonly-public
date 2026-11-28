-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Work Time - Sections (Module 2078)
-- ============================================================================

INSERT INTO `p_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(20781, 2078, 'basic', 'Basic Information', 'bi bi-stopwatch', 10, 1, 1, 1, 1, 1),
(20782, 2078, 'time_tracking', 'Time & Dates', 'bi bi-clock-history', 20, 0, 1, 1, 1, 1),
(20783, 2078, 'finance', 'Billing', 'bi bi-cash-coin', 30, 0, 1, 1, 1, 1),
(20784, 2078, 'description', 'Work Description', 'bi bi-card-text', 40, 0, 1, 1, 1, 1),
(20785, 2078, 'system', 'System', 'bi bi-gear', 50, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;
