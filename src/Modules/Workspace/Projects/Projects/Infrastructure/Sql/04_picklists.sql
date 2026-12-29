-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(110, 75, 'project_status', 'Project Status',
 'Project lifecycle and delivery stage', 1, 1, 1, 1),
(111, 75, 'project_type', 'Project Type',
 'Categorization of executed project type', 1, 1, 1, 1),
(112, 75, 'project_priority', 'Project Priority',
 'Project weight and execution priority', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`),
 `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(500, 110, 'planned', 'Planned', 10, 'info', 'bi bi-calendar-event', 1, 1, 1, 1),
(501, 110, 'in_progress', 'In Progress', 20, 'primary', 'bi bi-play-circle', 0, 1, 1, 1),
(502, 110, 'on_hold', 'On Hold', 30, 'warning', 'bi bi-pause-circle', 0, 1, 1, 1),
(503, 110, 'in_acceptance', 'Pending Approval', 40, 'purple', 'bi bi-clipboard-check', 0, 1, 1, 1),
(504, 110, 'completed', 'Completed', 50, 'success', 'bi bi-check2-circle', 0, 1, 1, 1),
(505, 110, 'cancelled', 'Cancelled', 60, 'secondary', 'bi bi-x-circle', 0, 1, 1, 1),
(510, 111, 'implementation', 'Deployment', 10, 'primary', 'bi bi-box-arrow-in-down', 1, 1, 1, 1),
(511, 111, 'maintenance', 'Maintenance', 20, 'info', 'bi bi-tools', 0, 1, 1, 1),
(512, 111, 'internal', 'Internal', 30, 'secondary', 'bi bi-building', 0, 1, 1, 1),
(513, 111, 'rnd', 'R&D', 40, 'warning', 'bi bi-lightbulb', 0, 1, 1, 1),
(520, 112, 'low', 'Low', 10, 'secondary', 'bi bi-arrow-down', 0, 1, 1, 1),
(521, 112, 'normal', 'Normal', 20, 'primary', 'bi bi-dash', 1, 1, 1, 1),
(522, 112, 'high', 'High', 30, 'warning', 'bi bi-arrow-up', 0, 1, 1, 1),
(523, 112, 'urgent', 'Urgent', 40, 'danger', 'bi bi-exclamation-triangle', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);
