-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(116, 77, 'task_status', 'Task Status',
 'Project task execution status', 1, 1, 1, 1),
(117, 77, 'task_type', 'Task Type',
 'Type of task to be performed in stage', 1, 1, 1, 1),
(118, 77, 'task_priority', 'Task Priority',
 'Task weight and execution priority', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`),
 `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(560, 116, 'planned', 'Planned', 10, 'info', 'bi bi-calendar-event', 1, 1, 1, 1),
(561, 116, 'in_progress', 'In Progress', 20, 'primary', 'bi bi-play-circle', 0, 1, 1, 1),
(562, 116, 'on_hold', 'On Hold', 30, 'warning', 'bi bi-pause-circle', 0, 1, 1, 1),
(563, 116, 'in_acceptance', 'Pending Approval', 40, 'purple', 'bi bi-clipboard-check', 0, 1, 1, 1),
(564, 116, 'completed', 'Completed', 50, 'success', 'bi bi-check2-circle', 0, 1, 1, 1),
(565, 116, 'cancelled', 'Cancelled', 60, 'secondary', 'bi bi-x-circle', 0, 1, 1, 1),
(570, 117, 'task', 'Task', 10, 'primary', 'bi bi-check2-square', 1, 1, 1, 1),
(571, 117, 'bug', 'Error', 20, 'danger', 'bi bi-bug', 0, 1, 1, 1),
(572, 117, 'feature', 'New Feature', 30, 'success', 'bi bi-plus-circle', 0, 1, 1, 1),
(573, 117, 'documentation', 'Documentation', 40, 'info', 'bi bi-file-earmark-text', 0, 1, 1, 1),
(574, 117, 'test', 'Test', 50, 'warning', 'bi bi-ui-checks', 0, 1, 1, 1),
(580, 118, 'low', 'Low', 10, 'secondary', 'bi bi-arrow-down', 0, 1, 1, 1),
(581, 118, 'normal', 'Normal', 20, 'primary', 'bi bi-dash', 1, 1, 1, 1),
(582, 118, 'high', 'High', 30, 'warning', 'bi bi-arrow-up', 0, 1, 1, 1),
(583, 118, 'urgent', 'Urgent', 40, 'danger', 'bi bi-exclamation-triangle', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);
