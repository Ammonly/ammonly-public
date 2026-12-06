-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Tickets - Picklists (Module 2050)
-- ============================================================================

INSERT INTO `p_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(60, 2050, 'ticket_type', 'Ticket Type', 'Problem or request type categorization', 1, 1, 1, 1),
(61, 2050, 'ticket_status', 'Ticket Status', 'Service ticket lifecycle stage', 1, 1, 1, 1),
(62, 2050, 'priority', 'Priority', 'Ticket weight and resolution priority', 1, 1, 1, 1),
(63, 2050, 'urgency', 'Urgency', 'Required issue response speed', 1, 1, 1, 1),
(64, 2050, 'impact', 'Impact', 'Impact scope of the issue on the organization', 1, 1, 1, 1),
(65, 2050, 'ticket_category', 'Ticket Category', 'Technical or business area', 1, 1, 1, 1),
(66, 2050, 'ticket_channel', 'Ticket Channel', 'Ticket origin intake source', 1, 1, 1, 1),
(67, 2050, 'resolution_code', 'Resolution Method', 'Resolution qualification code', 1, 1, 1, 1),
(68, 2050, 'sla_status', 'SLA Status', 'SLA compliance stage', 1, 1, 1, 1),
(214, 2050, 'ticket_pending_action', 'Pending Auto Action', 'Action executed when pending timer expires', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
  `label` = VALUES(`label`),
  `description` = VALUES(`description`),
  `is_active` = 1;

INSERT IGNORE INTO `p_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `is_default`, `is_active`,
 `created_by`, `owner`)
VALUES
-- ticket_type
(201, 60, 'incident',        'Incident (Outage)',   10, 'danger',    'bi bi-exclamation-octagon', 1, 1, 1, 1),
(202, 60, 'service_request', 'Service Request', 20, 'azure',     'bi bi-file-earmark-plus',   0, 1, 1, 1),
(203, 60, 'problem',         'System Problem',   30, 'warning',   'bi bi-lightning-charge',    0, 1, 1, 1),
(204, 60, 'change_request',  'Change Request',    40, 'purple',    'bi bi-arrow-repeat',        0, 1, 1, 1),
(205, 60, 'consultation',    'Consultation',         50, 'secondary', 'bi bi-question-circle',     0, 1, 1, 1),
-- ticket_status
(210, 61, 'verification',        'Verification',       10, 'azure',     'bi bi-search',          1, 1, 1, 1),
(211, 61, 'pending',             'Pending',        20, 'warning',   'bi bi-clock-history',   0, 1, 1, 1),
(9740, 61, 'pending_reminder', 'Pending Reminder', 22, 'warning', 'bi bi-alarm', 0, 1, 1, 1),
(9741, 61, 'pending_auto_close_success', 'Pending Auto-Close (+)', 24, 'teal', 'bi bi-hourglass-split', 0, 1, 1, 1),
(9742, 61, 'pending_auto_close_unsuccessful', 'Pending Auto-Close (-)', 26, 'orange',
 'bi bi-hourglass-bottom', 0, 1, 1, 1),
(212, 61, 'in_progress',         'In Progress',      30, 'primary',   'bi bi-arrow-clockwise', 0, 1, 1, 1),
(213, 61, 'awaiting_response',   'Awaiting Customer',  40, 'orange',    'bi bi-chat-left-dots',  0, 1, 1, 1),
(214, 61, 'awaiting_acceptance', 'Awaiting Acceptance',   50, 'purple',    'bi bi-clipboard-check', 0, 1, 1, 1),
(215, 61, 'closed',              'Closed',         60, 'success',   'bi bi-check2-circle',   0, 1, 1, 1),
(9747, 61, 'rejected',           'Rejected',       65, 'danger',    'bi bi-x-circle',        0, 1, 1, 1),
-- priority
(220, 62, 'p1_critical', 'Critical (P1)', 10, 'danger', 'bi bi-shield-fill-x',    0, 1, 1, 1),
(221, 62, 'p2_high',     'High (P2)',     20, 'orange', 'bi bi-arrow-up-circle',  0, 1, 1, 1),
(222, 62, 'p3_medium',   'Normal (P3)',   30, 'yellow', 'bi bi-dash-circle',      1, 1, 1, 1),
(223, 62, 'p4_low',      'Low (P4)',      40, 'azure',  'bi bi-arrow-down-circle',0, 1, 1, 1),
-- urgency
(230, 63, 'critical', 'Critical', 10, 'danger', 'bi bi-fire',                 0, 1, 1, 1),
(231, 63, 'high',     'High',    20, 'orange', 'bi bi-exclamation-triangle', 0, 1, 1, 1),
(232, 63, 'medium',   'Normal',  30, 'yellow', 'bi bi-clock',                1, 1, 1, 1),
(233, 63, 'low',      'Low',     40, 'azure',  'bi bi-hourglass',            0, 1, 1, 1),
-- impact
(240, 64, 'organization', 'Entire Organization', 10, 'danger',  'bi bi-building', 0, 1, 1, 1),
(241, 64, 'department',   'Department / Team',   20, 'warning', 'bi bi-people',   0, 1, 1, 1),
(242, 64, 'user',         'Single User', 30, 'azure',   'bi bi-person',   1, 1, 1, 1),
-- ticket_category
(250, 65, 'hardware', 'Hardware',         10, 'azure',     'bi bi-laptop',      0, 1, 1, 1),
(251, 65, 'software', 'Software', 20, 'success',   'bi bi-code-square', 1, 1, 1, 1),
(6531, 65, 'digital',  'Digitals',       30, 'purple',    'bi bi-cloud-check', 0, 1, 1, 1),
(253, 65, 'billing',  'Billing',    40, 'warning',   'bi bi-receipt',     0, 1, 1, 1),
(9881, 65, 'return', 'Product Return (14 days)', 42, 'teal', 'bi bi-arrow-return-left', 0, 1, 1, 1),
(9882, 65, 'complaint', 'Warranty Complaint (RMA)', 44, 'danger', 'bi bi-shield-exclamation', 0, 1, 1, 1),
(9883, 65, 'order_support', 'Order & Delivery', 46, 'info', 'bi bi-box-seam', 0, 1, 1, 1),
(254, 65, 'other',    'Other',           50, 'secondary', 'bi bi-three-dots',  0, 1, 1, 1),
-- ticket_channel
(260, 66, 'portal',         'Helpdesk Portal', 10, 'azure',   'bi bi-globe',     1, 1, 1, 1),
(261, 66, 'email',          'E-mail',          20, 'info',    'bi bi-envelope',  0, 1, 1, 1),
(262, 66, 'phone',          'Phone',         30, 'success', 'bi bi-telephone', 0, 1, 1, 1),
(263, 66, 'chat',           'Live Chat',     40, 'purple',  'bi bi-chat-dots', 0, 1, 1, 1),
(6651, 66, 'api_monitoring', 'Monitoring / API', 50, 'dark',   'bi bi-cpu',       0, 1, 1, 1),
-- resolution_code
(270, 67, 'resolved_success', 'Resolved Successfully', 10, 'success',   'bi bi-check-circle',      1, 1, 1, 1),
(271, 67, 'workaround',       'Workaround',  20, 'azure',     'bi bi-wrench-adjustable', 0, 1, 1, 1),
(272, 67, 'cannot_reproduce', 'Unreproducible',       30, 'secondary', 'bi bi-question-circle',   0, 1, 1, 1),
(273, 67, 'known_bug',        'Known Error',           40, 'warning',   'bi bi-bug',               0, 1, 1, 1),
(274, 67, 'rejected',         'Rejected',            50, 'danger',    'bi bi-x-circle',          0, 1, 1, 1),
-- sla_status
(280, 68, 'within_sla', 'Within SLA', 10, 'success', 'bi bi-check-circle',         1, 1, 1, 1),
(281, 68, 'at_risk',    'SLA At Risk', 20, 'warning', 'bi bi-exclamation-triangle', 0, 1, 1, 1),
(282, 68, 'breached',   'Breached',  30, 'danger',  'bi bi-x-octagon',            0, 1, 1, 1),
(9743, 68, 'paused',    'Paused (Awaiting Customer)', 40, 'secondary', 'bi bi-pause-circle', 0, 1, 1, 1),
-- ticket_pending_action
(9744, 214, 'remind_owner', 'Notify Engineer (Reminder)', 10, 'warning', 'bi bi-bell', 1, 1, 1, 1),
(9745, 214, 'auto_close_resolved', 'Auto-Close as Resolved (+)', 20, 'success', 'bi bi-check2-all', 0, 1, 1, 1),
(9746, 214, 'auto_close_unsuccessful', 'Auto-Close as Unresolved (-)', 30, 'danger', 'bi bi-x-circle', 0, 1, 1, 1);
