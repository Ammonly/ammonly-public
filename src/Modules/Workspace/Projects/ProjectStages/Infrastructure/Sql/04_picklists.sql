-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(113, 76, 'stage_status', 'Stage Status',
 'Current project stage execution status', 1, 1, 1, 1),
(114, 76, 'stage_type', 'Stage Type',
 'Phase categorization in project schedule', 1, 1, 1, 1),
(115, 76, 'stage_priority', 'Stage Priority',
 'Stage priority in WBS structure', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`),
 `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(530, 113, 'planned', 'Planned', 10, 'info', 'bi bi-calendar-event', 1, 1, 1, 1),
(531, 113, 'in_progress', 'In Progress', 20, 'primary', 'bi bi-play-circle', 0, 1, 1, 1),
(532, 113, 'on_hold', 'On Hold', 30, 'warning', 'bi bi-pause-circle', 0, 1, 1, 1),
(533, 113, 'in_acceptance', 'Pending Approval', 40, 'purple', 'bi bi-clipboard-check', 0, 1, 1, 1),
(534, 113, 'completed', 'Completed', 50, 'success', 'bi bi-check2-circle', 0, 1, 1, 1),
(535, 113, 'cancelled', 'Cancelled', 60, 'secondary', 'bi bi-x-circle', 0, 1, 1, 1),
(540, 114, 'analysis', 'Analysis', 10, 'info', 'bi bi-search', 0, 1, 1, 1),
(541, 114, 'design', 'Design', 20, 'azure', 'bi bi-pencil-square', 0, 1, 1, 1),
(542, 114, 'development', 'Development', 30, 'primary', 'bi bi-code-slash', 1, 1, 1, 1),
(543, 114, 'testing', 'Testing & QA', 40, 'warning', 'bi bi-bug', 0, 1, 1, 1),
(544, 114, 'deployment', 'Deployment', 50, 'danger', 'bi bi-rocket', 0, 1, 1, 1),
(545, 114, 'milestone', 'Milestone', 60, 'purple', 'bi bi-flag', 0, 1, 1, 1),
(550, 115, 'low', 'Low', 10, 'secondary', 'bi bi-arrow-down', 0, 1, 1, 1),
(551, 115, 'normal', 'Normal', 20, 'primary', 'bi bi-dash', 1, 1, 1, 1),
(552, 115, 'high', 'High', 30, 'warning', 'bi bi-arrow-up', 0, 1, 1, 1),
(553, 115, 'urgent', 'Urgent', 40, 'danger', 'bi bi-exclamation-triangle', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);
