-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Required Baseline Data: Complete User Picklist Values - Part 1: Core Picklists
-- ============================================================================
INSERT IGNORE INTO `c_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `is_default`, `is_active`,
 `created_by`, `owner`)
VALUES
-- Picklist 1: module_type
(1,  1, 'crud',      'Standard (CRUD)', 10, 'primary',   'bi bi-database',          1, 1, 1, 1),
(2,  1, 'dynamic',   'Dynamic',         20, 'info',      'bi bi-lightning',         0, 1, 1, 1),
-- Picklist 2: user_status
(5,  2, 'active',    'Active',            10, 'success',   'bi bi-check-circle',      1, 1, 1, 1),
(6,  2, 'inactive',  'Inactive',         20, 'warning',   'bi bi-pause-circle',      0, 1, 1, 1),
(7,  2, 'blocked',   'Blocked',        30, 'danger',    'bi bi-slash-circle',      0, 1, 1, 1),
(4,  2, 'virtual',   'Virtual',           40, 'info',      'bi bi-person-lock',       0, 1, 1, 1),
-- Picklist 3: filter_scope
(8,  3, 'public',    'Public',          10, 'primary',   'bi bi-globe',             1, 1, 1, 1),
(9,  3, 'private',   'Personal',       20, 'secondary', 'bi bi-lock',              0, 1, 1, 1),
-- Picklist 4: menu_type
(10, 4, 'view',      'Page Link',    10, 'primary',   'bi bi-link-45deg',        1, 1, 1, 1),
(11, 4, 'group',     'Group Header',     20, 'secondary', 'bi bi-folder',            0, 1, 1, 1),
(12, 4, 'separator', 'Line Separator',   30, 'secondary', 'bi bi-hr',                0, 1, 1, 1),
-- Picklist 5: uitype_category
(13, 5, 'textual',   'Text',           10, 'primary',   'bi bi-type',              1, 1, 1, 1),
(14, 5, 'numeric',   'Numeric',         20, 'azure',     'bi bi-123',               0, 1, 1, 1),
(15, 5, 'currency',  'Currency',           30, 'success',   'bi bi-currency-dollar',   0, 1, 1, 1),
(16, 5, 'date_time', 'Date & Time',        40, 'warning',   'bi bi-calendar-event',    0, 1, 1, 1),
(17, 5, 'boolean',   'Boolean',           50, 'teal',      'bi bi-toggle-on',         0, 1, 1, 1),
(18, 5, 'selection', 'Selection (Picklists)',  60, 'indigo',    'bi bi-list-check',        0, 1, 1, 1),
(19, 5, 'relational','Relational',          70, 'purple',    'bi bi-diagram-3',         0, 1, 1, 1),
(20, 5, 'display',   'Presentation',      80, 'dark',      'bi bi-eye',               0, 1, 1, 1),
-- Picklist 7: sort_order_direction
(26, 7, 'ASC',       'Ascending (ASC)',      10, 'info',      'bi bi-sort-alpha-down',   1, 1, 1, 1),
(27, 7, 'DESC',      'Descending (DESC)',    20, 'secondary', 'bi bi-sort-alpha-up-alt', 0, 1, 1, 1),
-- Picklist 8: user_locale
(28, 8, 'pl',        'Polish (PL)',        10, 'danger',    'bi bi-translate',         1, 1, 1, 1),
(29, 8, 'en',        'English (EN)',       20, 'primary',   'bi bi-translate',         0, 1, 1, 1),
-- Picklist 9: translation_category
(30, 9, 'app',       'Application',          10, 'primary',   'bi bi-window',            1, 1, 1, 1),
(31, 9, 'module',    'Module',              20, 'secondary', 'bi bi-box',               0, 1, 1, 1),
(32, 9, 'field',     'Field',               30, 'info',      'bi bi-input-cursor-text', 0, 1, 1, 1),
(33, 9, 'action',    'Action',              40, 'warning',   'bi bi-lightning',         0, 1, 1, 1),
(34, 9, 'message',   'Message',          50, 'success',   'bi bi-chat-dots',         0, 1, 1, 1),
(35, 9, 'auth',      'Authentication',        60, 'danger',    'bi bi-shield-lock',       0, 1, 1, 1),
(36, 9, 'filter',    'Filter',              70, 'purple',    'bi bi-funnel',            0, 1, 1, 1),
(37, 9, 'dashboard', 'Dashboard',          80, 'dark',      'bi bi-speedometer2',      0, 1, 1, 1),
-- Picklist 10: cron_job_status
(38, 10, 'idle',      'Pending',           10, 'secondary', 'bi bi-pause-circle',      1, 1, 1, 1),
(39, 10, 'running',   'Running',         20, 'info',      'bi bi-arrow-repeat',      0, 1, 1, 1),
(4101, 10, 'completed', 'Completed',     25, 'success',   'bi bi-check-circle',      0, 1, 1, 1),
(40, 10, 'success',   'Completed Successfully',30, 'success',   'bi bi-check2-all',        0, 1, 1, 1),
(4102, 10, '1',       'Completed Successfully',32, 'success',   'bi bi-check-circle',      0, 1, 1, 1),
(41, 10, 'failed',    'Execution Error',     40, 'danger',    'bi bi-exclamation-triangle',0,1, 1, 1),
(4103, 10, '0',       'Execution Error',     42, 'danger',    'bi bi-x-circle',          0, 1, 1, 1),
-- Picklist 11: queue_job_status
(42, 11, 'waiting',   'Queued',          10, 'secondary', 'bi bi-hourglass-split',   1, 1, 1, 1),
(43, 11, 'reserved',  'Fetched',            20, 'info',      'bi bi-arrow-right-circle', 0, 1, 1, 1),
(44, 11, 'done',      'Completed',           30, 'success',   'bi bi-check-circle',       0, 1, 1, 1),
-- Picklist 50: gender
(150, 50, 'female',   'Female',            10, 'purple',    'bi bi-gender-female',     0, 1, 1, 1),
(151, 50, 'male',     'Male',          20, 'azure',     'bi bi-gender-male',       0, 1, 1, 1),
(152, 50, 'other',    'Other / Unspecified',  30, 'secondary', 'bi bi-gender-ambiguous',  1, 1, 1, 1),
-- Picklist 51: company_status
(153, 51, 'lead',     'Lead',        10, 'azure',     'bi bi-star',              1, 1, 1, 1),
(154, 51, 'active',   'Active',            20, 'success',   'bi bi-check-circle',      0, 1, 1, 1),
(155, 51, 'lost',     'Lost',           30, 'danger',    'bi bi-x-circle',          0, 1, 1, 1),
(156, 51, 'inactive', 'Inactive',         40, 'secondary', 'bi bi-pause-circle',      0, 1, 1, 1),
-- Picklist 52: partner_status
(157, 52, 'lead',     'Lead',        10, 'azure',     'bi bi-star',              1, 1, 1, 1),
(158, 52, 'active',   'Active',            20, 'success',   'bi bi-check-circle',      0, 1, 1, 1),
(159, 52, 'lost',     'Lost',           30, 'danger',    'bi bi-x-circle',          0, 1, 1, 1),
(160, 52, 'inactive', 'Inactive',         40, 'secondary', 'bi bi-pause-circle',      0, 1, 1, 1),
-- Picklist 60: ticket_type
(201, 60, 'incident',        'Incident (Failure)',      10, 'danger',    'bi bi-exclamation-octagon', 1, 1, 1, 1),
(202, 60, 'service_request', 'Service Request',       20, 'azure',     'bi bi-file-earmark-plus',   0, 1, 1, 1),
(203, 60, 'problem',         'Problem',                30, 'warning',   'bi bi-lightning-charge',    0, 1, 1, 1),
(204, 60, 'change_request',  'Configuration Change',    40, 'purple',    'bi bi-arrow-repeat',        0, 1, 1, 1),
(205, 60, 'consultation',    'Question / Consultation',  50, 'secondary', 'bi bi-question-circle',     0, 1, 1, 1),
-- Picklist 61: ticket_status
(210, 61, 'verification',        'Verification',           10, 'azure',     'bi bi-search',              1, 1, 1, 1),
(211, 61, 'pending',             'Pending',            20, 'warning',   'bi bi-clock-history',       0, 1, 1, 1),
(9740, 61, 'pending_reminder', 'Pending Reminder', 22, 'warning', 'bi bi-alarm', 0, 1, 1, 1),
(9741, 61, 'pending_auto_close_success', 'Pending Auto-Close (+)', 24, 'teal', 'bi bi-hourglass-split', 0, 1, 1, 1),
(9742, 61, 'pending_auto_close_unsuccessful', 'Pending Auto-Close (-)', 26, 'orange',
 'bi bi-hourglass-bottom', 0, 1, 1, 1),
(212, 61, 'in_progress',         'In Progress',          30, 'primary',   'bi bi-arrow-clockwise',     0, 1, 1, 1),
(213, 61, 'awaiting_response',   'Awaiting Response',    40, 'orange',    'bi bi-chat-left-dots',      0, 1, 1, 1),
(214, 61, 'awaiting_acceptance', 'Awaiting Approval',   50, 'purple',    'bi bi-clipboard-check',     0, 1, 1, 1),
(215, 61, 'closed',              'Completed',            60, 'success',   'bi bi-check2-circle',       0, 1, 1, 1),
(9747, 61, 'rejected',           'Rejected',             65, 'danger',    'bi bi-x-circle',            0, 1, 1, 1),
-- Picklist 62: priority
(220, 62, 'p1_critical', 'Critical (P1)', 10, 'danger',  'bi bi-shield-fill-x',    0, 1, 1, 1),
(221, 62, 'p2_high',     'High (P2)',     20, 'orange',  'bi bi-arrow-up-circle',  0, 1, 1, 1),
(222, 62, 'p3_medium',   'Medium (P3)',     30, 'yellow',  'bi bi-dash-circle',      1, 1, 1, 1),
(223, 62, 'p4_low',      'Low (P4)',      40, 'azure',   'bi bi-arrow-down-circle',0, 1, 1, 1),
-- Picklist 63: urgency
(230, 63, 'critical', 'Critical', 10, 'danger', 'bi bi-fire',                 0, 1, 1, 1),
(231, 63, 'high',     'High',    20, 'orange', 'bi bi-exclamation-triangle', 0, 1, 1, 1),
(232, 63, 'medium',   'Medium',   30, 'yellow', 'bi bi-clock',                1, 1, 1, 1),
(233, 63, 'low',      'Low',     40, 'azure',  'bi bi-hourglass',            0, 1, 1, 1),
-- Picklist 64: impact
(240, 64, 'organization', 'Entire Organization',     10, 'danger',  'bi bi-building', 0, 1, 1, 1),
(241, 64, 'department',   'Department / Team',       20, 'warning', 'bi bi-people',   0, 1, 1, 1),
(242, 64, 'user',         'Single User',30, 'azure',   'bi bi-person',   1, 1, 1, 1),
-- Picklist 65: ticket_category
(250, 65, 'hardware', 'Hardware',         10, 'azure',     'bi bi-laptop',      0, 1, 1, 1),
(251, 65, 'software', 'Software', 20, 'success',   'bi bi-code-square', 1, 1, 1, 1),
(252, 65, 'license',  'License',       30, 'purple',    'bi bi-key',         0, 1, 1, 1),
(253, 65, 'billing',  'Billing',    40, 'warning',   'bi bi-receipt',     0, 1, 1, 1),
(9881, 65, 'return', 'Product Return (14 days)', 42, 'teal', 'bi bi-arrow-return-left', 0, 1, 1, 1),
(9882, 65, 'complaint', 'Warranty Complaint (RMA)', 44, 'danger', 'bi bi-shield-exclamation', 0, 1, 1, 1),
(9883, 65, 'order_support', 'Order & Delivery', 46, 'info', 'bi bi-box-seam', 0, 1, 1, 1),
(254, 65, 'other',    'Other',           50, 'secondary', 'bi bi-three-dots',  0, 1, 1, 1),
-- Picklist 66: ticket_channel
(260, 66, 'portal',         'Customer Portal',   10, 'azure',     'bi bi-globe',           1, 1, 1, 1),
(261, 66, 'email',          'Email',           20, 'info',      'bi bi-envelope',        0, 1, 1, 1),
(262, 66, 'phone',          'Phone',          30, 'success',   'bi bi-telephone',       0, 1, 1, 1),
(263, 66, 'chat',           'Chat',             40, 'purple',    'bi bi-chat-dots',       0, 1, 1, 1),
(264, 66, 'in_person',      'In Person',        50, 'yellow',    'bi bi-person-standing', 0, 1, 1, 1),
(265, 66, 'api_monitoring', 'Monitoring / API', 60, 'dark',      'bi bi-cpu',             0, 1, 1, 1),
-- Picklist 67: resolution_code
(270, 67, 'resolved_success', 'Resolved Successfully',
 10, 'success',   'bi bi-check-circle',       1, 1, 1, 1),
(271, 67, 'workaround',       'Workaround',
 20, 'azure',     'bi bi-wrench-adjustable',  0, 1, 1, 1),
(272, 67, 'cannot_reproduce', 'Unable to reproduce',
 30, 'secondary', 'bi bi-question-circle',    0, 1, 1, 1),
(273, 67, 'known_bug',        'Software Bug',
 40, 'warning',   'bi bi-bug',                0, 1, 1, 1),
(274, 67, 'rejected',         'Rejected / Out of Scope',     50, 'danger',    'bi bi-x-circle',           0, 1, 1, 1),
-- Picklist 68: sla_status
(280, 68, 'within_sla', 'Within SLA',     10, 'success', 'bi bi-check-circle',        1, 1, 1, 1),
(281, 68, 'at_risk',    'At Risk',    20, 'warning', 'bi bi-exclamation-triangle',0, 1, 1, 1),
(282, 68, 'breached',   'Breached', 30, 'danger',  'bi bi-x-octagon',           0, 1, 1, 1),
-- Picklist 70: contract_type
(301, 70, 'sla_support',   'SLA / Technical Support Agreement', 10, 'azure',   'bi bi-shield-check',   1, 1, 1, 1),
(302, 70, 'fixed_monthly', 'Flat-rate Subscription',              20, 'success', 'bi bi-calendar-check', 0, 1, 1, 1),
(303, 70, 'prepaid_hours', 'Hours Package (Prepaid / T&M)',     30, 'purple',  'bi bi-clock-history',  0, 1, 1, 1),
(304, 70, 'project_fixed', 'Deployment / Project Agreement',    40, 'warning', 'bi bi-kanban',         0, 1, 1, 1),
(305, 70, 'saas_license',  'SaaS License Subscription',       50, 'info',    'bi bi-cloud-check',    0, 1, 1, 1),
-- Picklist 71: contract_status
(310, 71, 'draft',       'Draft',          10, 'secondary', 'bi bi-pencil-square',  1, 1, 1, 1),
(311, 71, 'negotiation', 'In Negotiation', 20, 'azure',     'bi bi-chat-left-text', 0, 1, 1, 1),
(312, 71, 'active',      'Active',        30, 'success',   'bi bi-check-circle',   0, 1, 1, 1),
(313, 71, 'suspended',   'On Hold',     40, 'warning',   'bi bi-pause-circle',   0, 1, 1, 1),
(314, 71, 'expired',     'Expired',        50, 'danger',    'bi bi-calendar-x',     0, 1, 1, 1),
(315, 71, 'terminated',  'Resolved',     60, 'dark',      'bi bi-slash-circle',   0, 1, 1, 1),
-- Picklist 72: sla_level
(7201, 72, 'no_sla',   'Hidden SLA (Standard / Best Effort)',       10, 'secondary', 'bi bi-dash-circle', 1, 1, 1, 1),
(7202, 72, 'bronze',   'Bronze (Business Days 8-16, NBD)',          20, 'warning',   'bi bi-award',       0, 1, 1, 1),
(7203, 72, 'silver',   'Silver (Business Days 7-19, 4h)',           30, 'info',      'bi bi-award-fill',  0, 1, 1, 1),
(7204, 72, 'gold',     'Gold (24/7 Support, 2h Response)',          40, 'yellow',    'bi bi-star-fill',   0, 1, 1, 1),
(324, 72, 'platinum', 'Platinum (24/7 Support, 15m Response)', 50, 'purple',    'bi bi-gem',         0, 1, 1, 1),
(325, 72, 'custom',   'Custom',                     60, 'azure',     'bi bi-sliders',     0, 1, 1, 1),
-- Picklist 73: support_hours
(7301, 73, 'none',          'No Guaranteed Window', 10, 'secondary', 'bi bi-dash',  1, 1, 1, 1),
(7302, 73, 'business_8_16', 'Business Days 8:00 - 16:00', 20, 'azure',     'bi bi-sun',   0, 1, 1, 1),
(7303, 73, 'extended_7_19', 'Business Days 7:00 - 19:00', 30, 'info',      'bi bi-clock', 0, 1, 1, 1),
(333, 73, '24_7_365',      '24/7/365 Non-stop',      40, 'purple',    'bi bi-stars', 0, 1, 1, 1),
-- Picklist 74: billing_frequency
(340, 74, 'monthly',     'Monthly', 10, 'azure',     'bi bi-calendar-month', 1, 1, 1, 1),
(341, 74, 'quarterly',   'Quarterly',  20, 'info',      'bi bi-calendar3',      0, 1, 1, 1),
(7401, 74, 'semi_annual', 'Semi-annually',  30, 'purple',    'bi bi-calendar-range', 0, 1, 1, 1),
(343, 74, 'annual',      'Annually',     40, 'success',   'bi bi-calendar-check', 0, 1, 1, 1),
(344, 74, 'one_time',    'One-time', 50, 'secondary', 'bi bi-cash',           0, 1, 1, 1),
-- Picklist 75: currency
(350, 75, 'PLN', 'PLN', 10, 'azure',   'bi bi-currency-dollar', 1, 1, 1, 1),
(351, 75, 'EUR', 'EUR (€)',  20, 'info',    'bi bi-currency-euro',   0, 1, 1, 1),
(352, 75, 'USD', 'USD ($)',  30, 'success', 'bi bi-currency-dollar', 0, 1, 1, 1),
(353, 75, 'GBP', 'GBP (£)',  40, 'purple',  'bi bi-currency-pound',  0, 1, 1, 1),
-- Picklist 150: action_category
(190, 150, 'grid_bulk',     'Bulk Action (DataGrid)',   10, 'primary',   'bi bi-lightning-charge',  1, 1, 1, 1),
(191, 150, 'grid_toolbar',  'DataGrid Toolbar', 20, 'info',      'bi bi-layout-sidebar',    0, 1, 1, 1),
(192, 150, 'record_row',    'Record Row (DataGrid)', 30, 'warning',   'bi bi-list-task',         0, 1, 1, 1),
(193, 150, 'record_detail', 'Detail View', 40, 'secondary', 'bi bi-card-heading',     0, 1, 1, 1),
-- Picklist 151: action_target_type
(194, 151, 'bulk',          'Bulk (Multiple Records)',   10, 'primary',   'bi bi-check2-square',     1, 1, 1, 1),
(195, 151, 'single',        'Single (One Record)', 20, 'secondary', 'bi bi-square',            0, 1, 1, 1),
-- Picklist 80: special_access (0=Blocked/Hidden, 1=Available, 2=Archived, 3=Deleted)
(383, 80, '0', 'Blocked/Hidden', 10, 'secondary', 'bi bi-dash-circle',       0, 1, 1, 1),
(380, 80, '1', 'Available',      20, 'success',   'bi bi-check-circle-fill', 1, 1, 1, 1),
(381, 80, '2', 'Archived',       30, 'warning',   'bi bi-archive-fill',      0, 1, 1, 1),
(382, 80, '3', 'Deleted',        40, 'danger',    'bi bi-trash-fill',        0, 1, 1, 1),
-- Picklist 90: user_meeting_duration
(390, 90, '10',  '10 min',  10, 'secondary', 'bi bi-clock', 0, 1, 1, 1),
(391, 90, '15',  '15 min',  20, 'info',      'bi bi-clock', 0, 1, 1, 1),
(392, 90, '20',  '20 min',  30, 'info',      'bi bi-clock', 0, 1, 1, 1),
(393, 90, '30',  '30 min',  40, 'primary',   'bi bi-clock', 1, 1, 1, 1),
(394, 90, '45',  '45 min',  50, 'primary',   'bi bi-clock', 0, 1, 1, 1),
(395, 90, '60',  '60 min',  60, 'warning',   'bi bi-clock', 0, 1, 1, 1),
(396, 90, '90',  '90 min',  70, 'warning',   'bi bi-clock', 0, 1, 1, 1),
(397, 90, '120', '120 min', 80, 'danger',    'bi bi-clock', 0, 1, 1, 1),
(398, 90, '180', '180 min', 90, 'danger',    'bi bi-clock', 0, 1, 1, 1),
(399, 90, '240', '240 min', 100,'danger',    'bi bi-clock', 0, 1, 1, 1),
-- Picklist 91: user_time_precision
(400, 91, '1',   '1 min',   10, 'secondary', 'bi bi-stopwatch', 0, 1, 1, 1),
(401, 91, '5',   '5 min',   20, 'primary',   'bi bi-stopwatch', 1, 1, 1, 1),
(402, 91, '15',  '15 min',  30, 'warning',   'bi bi-stopwatch', 0, 1, 1, 1),
-- Picklist 95: product_status
(410, 95, 'planned',   'Planned',    10, 'info',      'bi bi-calendar-check',    1, 1, 1, 1),
(411, 95, 'in_sale',   'In Sale',  20, 'success',   'bi bi-cart-check',        0, 1, 1, 1),
(412, 95, 'suspended', 'Suspended',   30, 'warning',   'bi bi-pause-circle',      0, 1, 1, 1),
(413, 95, 'ended',     'Completed',   40, 'secondary', 'bi bi-check2-all',        0, 1, 1, 1),
-- Picklist 96: product_category
(420, 96, 'it_hardware', 'Hardware IT',      10, 'primary',   'bi bi-laptop',          1, 1, 1, 1),
(421, 96, 'software',    'Software', 20, 'azure',     'bi bi-code-slash',      0, 1, 1, 1),
(422, 96, 'networking',  'Networks & Servers',30, 'teal',      'bi bi-router',          0, 1, 1, 1),
(423, 96, 'accessories', 'Accessories',      40, 'info',      'bi bi-headphones',      0, 1, 1, 1),
(424, 96, 'other',       'Other',           50, 'secondary', 'bi bi-box',             0, 1, 1, 1),
-- Picklist 97: product_manufacturers
(430, 97, 'dell',      'Dell',      10, 'primary',   'bi bi-building',    0, 1, 1, 1),
(431, 97, 'hp',        'HP',        20, 'info',      'bi bi-building',    0, 1, 1, 1),
(432, 97, 'lenovo',    'Lenovo',    30, 'danger',    'bi bi-building',    0, 1, 1, 1),
(433, 97, 'apple',     'Apple',     40, 'dark',      'bi bi-apple',       0, 1, 1, 1),
(434, 97, 'cisco',     'Cisco',     50, 'azure',     'bi bi-hdd-network', 0, 1, 1, 1),
(435, 97, 'microsoft', 'Microsoft', 60, 'warning',   'bi bi-microsoft',   0, 1, 1, 1),
(436, 97, 'other',     'Other',      70, 'secondary', 'bi bi-tag',         1, 1, 1, 1),
-- Picklist 98: service_status
(440, 98, 'planned',   'Planned',    10, 'info',      'bi bi-calendar-check',    1, 1, 1, 1),
(441, 98, 'in_sale',   'In Sale',  20, 'success',   'bi bi-cart-check',        0, 1, 1, 1),
(442, 98, 'suspended', 'Suspended',   30, 'warning',   'bi bi-pause-circle',      0, 1, 1, 1),
(443, 98, 'ended',     'Completed',   40, 'secondary', 'bi bi-check2-all',        0, 1, 1, 1),
-- Picklist 99: service_category
(450, 99, 'implementation',     'Deployments',            10, 'primary',   'bi bi-gear-fill',          1, 1, 1, 1),
(451, 99, 'support_maintenance','Support & Service',     20, 'success',   'bi bi-tools',              0, 1, 1, 1),
(452, 99, 'consulting',         'Consulting & Audits', 30, 'azure',     'bi bi-chat-square-text',   0, 1, 1, 1),
(453, 99, 'cloud_hosting',      'Cloud Services',      40, 'teal',      'bi bi-cloud',              0, 1, 1, 1),
(454, 99, 'training',           'Training',            50, 'warning',   'bi bi-mortarboard',        0, 1, 1, 1),
(455, 99, 'other',              'Other',                 60, 'secondary', 'bi bi-briefcase',          0, 1, 1, 1),
-- Picklist 100: sold_item_status
(460, 100, 'active',     'Active',      10, 'success',   'bi bi-check-circle',        1, 1, 1, 1),
(461, 100, 'terminated', 'Completed',   20, 'secondary', 'bi bi-x-circle',            0, 1, 1, 1),
(462, 100, 'suspended',  'Suspended',   30, 'warning',   'bi bi-pause-circle',        0, 1, 1, 1),
(463, 100, 'complaint',  'Under Claim', 40, 'danger',    'bi bi-exclamation-triangle',0, 1, 1, 1),
(464, 100, 'returned',   'Returned',    50, 'dark',      'bi bi-arrow-return-left',   0, 1, 1, 1),
(465, 100, 'cancelled',  'Cancelled',   60, 'secondary', 'bi bi-slash-circle',        0, 1, 1, 1),
(466, 100, 'expired',    'Expired',     70, 'danger',    'bi bi-exclamation-octagon', 0, 1, 1, 1),
-- Picklist 210: digital_status
(9701, 210, 'planned',   'Planned',     10, 'info',      'bi bi-calendar-check',      1, 1, 1, 1),
(9702, 210, 'in_sale',   'In Sale',     20, 'success',   'bi bi-cart-check',          0, 1, 1, 1),
(9703, 210, 'suspended', 'Suspended',   30, 'warning',   'bi bi-pause-circle',        0, 1, 1, 1),
(9704, 210, 'ended',     'Completed',   40, 'secondary', 'bi bi-check2-all',          0, 1, 1, 1),
-- Picklist 211: digital_category
(9710, 211, 'license',      'License',               10, 'primary',   'bi bi-key',                    1, 1, 1, 1),
(9711, 211, 'subscription', 'Subscription',          20, 'success',   'bi bi-arrow-repeat',           0, 1, 1, 1),
(9712, 211, 'saas',         'SaaS / Cloud',          30, 'cyan',      'bi bi-cloud-check',            0, 1, 1, 1),
(9713, 211, 'ebook_file',   'E-book / Digital File', 40, 'indigo',    'bi bi-file-earmark-arrow-down',0, 1, 1, 1),
(9714, 211, 'voucher',      'Voucher / Code',        50, 'pink',      'bi bi-ticket-perforated',      0, 1, 1, 1),
(9715, 211, 'course',       'Course / Training',     60, 'warning',   'bi bi-mortarboard',            0, 1, 1, 1),
(9716, 211, 'support_pack', 'Support Pack',          70, 'teal',      'bi bi-shield-check',           0, 1, 1, 1),
(9717, 211, 'other',        'Other',                 80, 'secondary', 'bi bi-box',                    0, 1, 1, 1),
-- Picklist 212: sold_item_type
(9720, 212, 'product', 'Product', 10, 'primary', 'bi bi-box-seam',    1, 1, 1, 1),
(9721, 212, 'service', 'Service', 20, 'teal',    'bi bi-tools',       0, 1, 1, 1),
(9722, 212, 'digital', 'Digital', 30, 'cyan',    'bi bi-cloud-check', 0, 1, 1, 1);
