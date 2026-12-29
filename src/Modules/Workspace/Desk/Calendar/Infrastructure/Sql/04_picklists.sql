-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Calendar - Picklists (Module 84)
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(85, 84, 'calendar_event_type', 'Event Type', 'Type of calendar meeting or task affair', 1, 1, 1, 1),
(86, 84, 'calendar_status', 'Event Status', 'Lifecycle phase of calendar event', 1, 1, 1, 1),
(87, 84, 'calendar_priority', 'Priority', 'Schedule urgency and priority weight', 1, 1, 1, 1),
(88, 84, 'calendar_reminder', 'Reminder', 'Advance notification lead time', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_editable`, `is_active`, `created_by`, `owner`)
VALUES
(8401, 85, 'meeting', 'Meeting', 10, 'primary', 'bi bi-people', 1, 1, 1, 1, 1),
(8402, 85, 'call', 'Call', 20, 'info', 'bi bi-telephone', 0, 1, 1, 1, 1),
(8403, 85, 'task', 'Task', 30, 'warning', 'bi bi-check2-square', 0, 1, 1, 1, 1),
(8404, 85, 'presentation', 'Presentation', 40, 'indigo', 'bi bi-display', 0, 1, 1, 1, 1),
(8405, 85, 'review', 'Review', 50, 'success', 'bi bi-clipboard-check', 0, 1, 1, 1, 1),

(8406, 86, 'planned', 'Planned', 10, 'info', 'bi bi-calendar-event', 1, 0, 1, 1, 1),
(8407, 86, 'in_progress', 'In Progress', 20, 'warning', 'bi bi-play-circle', 0, 0, 1, 1, 1),
(8408, 86, 'overdue', 'Overdue', 30, 'danger', 'bi bi-exclamation-triangle', 0, 0, 1, 1, 1),
(8409, 86, 'completed', 'Completed', 40, 'success', 'bi bi-check2-circle', 0, 1, 1, 1, 1),
(8410, 86, 'cancelled', 'Cancelled', 50, 'secondary', 'bi bi-x-circle', 0, 1, 1, 1, 1),
(8411, 86, 'postponed', 'Postponed', 60, 'dark', 'bi bi-arrow-repeat', 0, 1, 1, 1, 1),

(8412, 87, 'low', 'Low', 10, 'secondary', 'bi bi-arrow-down', 0, 1, 1, 1, 1),
(8413, 87, 'normal', 'Normal', 20, 'primary', 'bi bi-dash', 1, 1, 1, 1, 1),
(8414, 87, 'high', 'High', 30, 'warning', 'bi bi-arrow-up', 0, 1, 1, 1, 1),
(8415, 87, 'urgent', 'Urgent', 40, 'danger', 'bi bi-exclamation-triangle', 0, 1, 1, 1, 1),

(8416, 88, '0', 'No Reminder', 10, 'secondary', 'bi bi-bell-slash', 0, 1, 1, 1, 1),
(8417, 88, '5', '5 minutes before', 20, 'info', 'bi bi-bell', 0, 1, 1, 1, 1),
(8418, 88, '15', '15 minutes before', 30, 'primary', 'bi bi-bell', 1, 1, 1, 1, 1),
(8419, 88, '30', '30 minutes before', 40, 'primary', 'bi bi-bell', 0, 1, 1, 1, 1),
(8420, 88, '60', '1 hour before', 50, 'warning', 'bi bi-bell', 0, 1, 1, 1, 1),
(8421, 88, '120', '2 hours before', 55, 'warning', 'bi bi-bell', 0, 1, 1, 1, 1),
(8422, 88, '1440', '1 day before', 60, 'danger', 'bi bi-bell', 0, 1, 1, 1, 1),
(8423, 88, '2880', '2 days before', 70, 'danger', 'bi bi-bell', 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`),
    `is_editable` = VALUES(`is_editable`),
    `is_active` = 1;
