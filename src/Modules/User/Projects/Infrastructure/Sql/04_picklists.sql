-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Projects - Picklists (Modules 75, 76, 77)
-- ============================================================================

INSERT INTO `p_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(110, 75, 'project_status', 'Project Status',
 'Project lifecycle and delivery stage', 1, 1, 1, 1),
(111, 75, 'project_type', 'Project Type',
 'Categorization of executed project type', 1, 1, 1, 1),
(112, 75, 'project_priority', 'Project Priority',
 'Project weight and execution priority', 1, 1, 1, 1),
(113, 76, 'stage_status', 'Stage Status',
 'Current project stage execution status', 1, 1, 1, 1),
(114, 76, 'stage_type', 'Stage Type',
 'Phase categorization in project schedule', 1, 1, 1, 1),
(115, 76, 'stage_priority', 'Stage Priority',
 'Stage priority in WBS structure', 1, 1, 1, 1),
(116, 77, 'task_status', 'Task Status',
 'Project task execution status', 1, 1, 1, 1),
(117, 77, 'task_type', 'Task Type',
 'Type of task to be performed in stage', 1, 1, 1, 1),
(118, 77, 'task_priority', 'Task Priority',
 'Task weight and execution priority', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `description` = VALUES(`description`);

INSERT INTO `p_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
-- Picklist 110: project_status
(500, 110, 'planned', 'Planned', 10, 'info', 'bi bi-calendar-event', 1, 1, 1, 1),
(501, 110, 'in_progress', 'In Progress', 20, 'primary', 'bi bi-play-circle', 0, 1, 1, 1),
(502, 110, 'on_hold', 'On Hold', 30, 'warning', 'bi bi-pause-circle', 0, 1, 1, 1),
(503, 110, 'in_acceptance', 'Pending Approval', 40, 'purple', 'bi bi-clipboard-check', 0, 1, 1, 1),
(504, 110, 'completed', 'Completed', 50, 'success', 'bi bi-check2-circle', 0, 1, 1, 1),
(505, 110, 'cancelled', 'Cancelled', 60, 'secondary', 'bi bi-x-circle', 0, 1, 1, 1),

-- Picklist 111: project_type
(510, 111, 'implementation', 'Deployment', 10, 'primary', 'bi bi-box-arrow-in-down', 1, 1, 1, 1),
(511, 111, 'maintenance', 'Maintenance', 20, 'info', 'bi bi-tools', 0, 1, 1, 1),
(512, 111, 'internal', 'Internal', 30, 'secondary', 'bi bi-building', 0, 1, 1, 1),
(513, 111, 'rnd', 'R&D', 40, 'warning', 'bi bi-lightbulb', 0, 1, 1, 1),

-- Picklist 112: project_priority
(520, 112, 'low', 'Low', 10, 'secondary', 'bi bi-arrow-down', 0, 1, 1, 1),
(521, 112, 'normal', 'Normal', 20, 'primary', 'bi bi-dash', 1, 1, 1, 1),
(522, 112, 'high', 'High', 30, 'warning', 'bi bi-arrow-up', 0, 1, 1, 1),
(523, 112, 'urgent', 'Urgent', 40, 'danger', 'bi bi-exclamation-triangle', 0, 1, 1, 1),

-- Picklist 113: stage_status
(530, 113, 'planned', 'Planned', 10, 'info', 'bi bi-calendar-event', 1, 1, 1, 1),
(531, 113, 'in_progress', 'In Progress', 20, 'primary', 'bi bi-play-circle', 0, 1, 1, 1),
(532, 113, 'on_hold', 'On Hold', 30, 'warning', 'bi bi-pause-circle', 0, 1, 1, 1),
(533, 113, 'in_acceptance', 'Pending Approval', 40, 'purple', 'bi bi-clipboard-check', 0, 1, 1, 1),
(534, 113, 'completed', 'Completed', 50, 'success', 'bi bi-check2-circle', 0, 1, 1, 1),
(535, 113, 'cancelled', 'Cancelled', 60, 'secondary', 'bi bi-x-circle', 0, 1, 1, 1),

-- Picklist 114: stage_type
(540, 114, 'analysis', 'Analysis', 10, 'info', 'bi bi-search', 0, 1, 1, 1),
(541, 114, 'design', 'Design', 20, 'azure', 'bi bi-pencil-square', 0, 1, 1, 1),
(542, 114, 'development', 'Development', 30, 'primary', 'bi bi-code-slash', 1, 1, 1, 1),
(543, 114, 'testing', 'Testing & QA', 40, 'warning', 'bi bi-bug', 0, 1, 1, 1),
(544, 114, 'deployment', 'Deployment', 50, 'danger', 'bi bi-rocket', 0, 1, 1, 1),
(545, 114, 'milestone', 'Milestone', 60, 'purple', 'bi bi-flag', 0, 1, 1, 1),

-- Picklist 115: stage_priority
(550, 115, 'low', 'Low', 10, 'secondary', 'bi bi-arrow-down', 0, 1, 1, 1),
(551, 115, 'normal', 'Normal', 20, 'primary', 'bi bi-dash', 1, 1, 1, 1),
(552, 115, 'high', 'High', 30, 'warning', 'bi bi-arrow-up', 0, 1, 1, 1),
(553, 115, 'urgent', 'Urgent', 40, 'danger', 'bi bi-exclamation-triangle', 0, 1, 1, 1),

-- Picklist 116: task_status
(560, 116, 'planned', 'Planned', 10, 'info', 'bi bi-calendar-event', 1, 1, 1, 1),
(561, 116, 'in_progress', 'In Progress', 20, 'primary', 'bi bi-play-circle', 0, 1, 1, 1),
(562, 116, 'on_hold', 'On Hold', 30, 'warning', 'bi bi-pause-circle', 0, 1, 1, 1),
(563, 116, 'in_acceptance', 'Pending Approval', 40, 'purple', 'bi bi-clipboard-check', 0, 1, 1, 1),
(564, 116, 'completed', 'Completed', 50, 'success', 'bi bi-check2-circle', 0, 1, 1, 1),
(565, 116, 'cancelled', 'Cancelled', 60, 'secondary', 'bi bi-x-circle', 0, 1, 1, 1),

-- Picklist 117: task_type
(570, 117, 'task', 'Task', 10, 'primary', 'bi bi-check2-square', 1, 1, 1, 1),
(571, 117, 'bug', 'Error', 20, 'danger', 'bi bi-bug', 0, 1, 1, 1),
(572, 117, 'feature', 'New Feature', 30, 'success', 'bi bi-plus-circle', 0, 1, 1, 1),
(573, 117, 'documentation', 'Documentation', 40, 'info', 'bi bi-file-earmark-text', 0, 1, 1, 1),
(574, 117, 'test', 'Test', 50, 'warning', 'bi bi-ui-checks', 0, 1, 1, 1),

-- Picklist 118: task_priority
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
