-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/ProcessTargets - Picklists (Modules 109 & 2109)
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(290, 109, 'target_metric_type', 'Target Metric Type', 'Aggregation function for process targets', 1, 1, 1, 1),
(291, 109, 'target_period_type', 'Target Period Type', 'Time horizon for process targets', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `module_id` = VALUES(`module_id`),
    `name` = VALUES(`name`),
    `label` = VALUES(`label`),
    `description` = VALUES(`description`),
    `is_active` = VALUES(`is_active`),
    `is_system` = VALUES(`is_system`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `is_default`, `is_active`,
 `created_by`, `owner`)
VALUES
(86401, 290, 'sum_field', 'Sum of Monetary / Numeric Field', 10, 'primary', 'bi bi-calculator', 1, 1, 1, 1),
(86402, 290, 'count_records', 'Count of Qualified Records', 20, 'info', 'bi bi-hash', 0, 1, 1, 1),
(86501, 291, 'monthly', 'Monthly', 10, 'primary', 'bi bi-calendar-month', 1, 1, 1, 1),
(86502, 291, 'quarterly', 'Quarterly', 20, 'azure', 'bi bi-calendar3-range', 0, 1, 1, 1),
(86503, 291, 'yearly', 'Yearly', 30, 'purple', 'bi bi-calendar-check', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `picklist_id` = VALUES(`picklist_id`),
    `value` = VALUES(`value`),
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`),
    `is_active` = VALUES(`is_active`);
