-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Contracts (#51): Sections
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`, `is_active`, `is_system`, `created_by`,
 `owner`)
VALUES
(5101, 51, 'basic', 'Basic', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(5102, 51, 'dates', 'Validity & Dates', 'bi bi-calendar-range', 20, 0, 1, 1, 1, 1),
(5103, 51, 'sla_terms', 'SLA Terms', 'bi bi-shield-check', 30, 0, 1, 1, 1, 1),
(5104, 51, 'budget_finance', 'Finance & Billing', 'bi bi-cash-coin', 40, 0, 1, 1, 1, 1),
(5105, 51, 'scope', 'Scope & Exclusions', 'bi bi-card-checklist', 50, 0, 1, 1, 1, 1),
(5106, 51, 'system', 'System', 'bi bi-gear', 60, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_active` = 1;
