-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Contracts - Sections (Module 2051)
-- ============================================================================

INSERT INTO `p_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(20511, 2051, 'basic', 'Basic Information', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(20512, 2051, 'dates', 'Validity & Dates', 'bi bi-calendar-range', 20, 0, 1, 1, 1, 1),
(20513, 2051, 'sla_terms', 'SLA Terms', 'bi bi-shield-check', 30, 0, 1, 1, 1, 1),
(20514, 2051, 'budget_finance', 'Finance & Billing', 'bi bi-cash-coin', 40, 0, 1, 1, 1, 1),
(20515, 2051, 'scope', 'Scope & Exclusions', 'bi bi-card-checklist', 50, 0, 1, 1, 1, 1),
(20516, 2051, 'system', 'System', 'bi bi-gear', 60, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;
