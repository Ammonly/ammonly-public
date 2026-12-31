-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Required Baseline Data: Complete Admin Picklist Values (t1_core_picklist_value_records)
-- ============================================================================
INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `is_default`, `is_active`,
 `created_by`, `owner`)
VALUES
-- Picklist 1: module_type
(1,  1, 'crud',      'Standard (CRUD)', 10, 'primary',   'bi bi-database',          1, 1, 1, 1),
(2,  1, 'dynamic',   'Dynamic',         20, 'info',      'bi bi-lightning',         0, 1, 1, 1),
(3,  1, 'log',       'Audit / Log',     30, 'secondary', 'bi bi-journal-text',      0, 1, 1, 1),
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
-- Picklist 6: settings_category
(21, 6, 'general',   'General',             10, 'primary',   'bi bi-sliders',           1, 1, 1, 1),
(22, 6, 'system',    'System',          20, 'danger',    'bi bi-gear',              0, 1, 1, 1),
(23, 6, 'security',  'Security',     30, 'warning',   'bi bi-shield-lock',       0, 1, 1, 1),
(24, 6, 'mail',      'Webmail',             40, 'info',      'bi bi-envelope',          0, 1, 1, 1),
(25, 6, 'theme',     'Visual Theme',    50, 'purple',    'bi bi-palette',           0, 1, 1, 1),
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
(42,   11, 'pending',              'Queued',                 10, 'secondary', 'bi bi-hourglass-split',   1, 1, 1, 1),
(9651, 11, 'queued_control_plane', 'Queued (Control Plane)', 15, 'warning',   'bi bi-cloud-arrow-up',    0, 1, 1, 1),
(43,   11, 'running',              'In Progress',            20, 'primary',   'bi bi-arrow-repeat',      0, 1, 1, 1),
(9650, 11, 'processing',           'Processing',             25, 'info',      'bi bi-gear-wide-connected', 0, 1, 1, 1),
(44,   11, 'completed',            'Completed',              30, 'success',   'bi bi-check-circle',      0, 1, 1, 1),
(9652, 11, 'failed',               'Failed',                 40, 'danger',    'bi bi-x-circle',          0, 1, 1, 1),
(9653, 11, 'cancelled',            'Cancelled',              50, 'dark',      'bi bi-slash-circle',      0, 1, 1, 1),
-- Picklist 12: smtp_security
(45, 12, 'tls',       'STARTTLS (587)',     10, 'success',   'bi bi-shield-check',      1, 1, 1, 1),
(46, 12, 'ssl',       'SSL/TLS (465)',      20, 'primary',   'bi bi-shield-lock',       0, 1, 1, 1),
-- Picklist 13: smtp_auth_method
(47, 13, 'login',     'LOGIN',              10, 'primary',   'bi bi-key',               1, 1, 1, 1),
(48, 13, 'plain',     'PLAIN',              20, 'secondary', 'bi bi-card-text',         0, 1, 1, 1),
(49, 13, 'cram-md5',  'CRAM-MD5',           30, 'info',      'bi bi-fingerprint',       0, 1, 1, 1),
-- Picklist 14: mail_dispatch_mode
(50, 14, 'automatic', 'Automatic (CRON)',10,'success',   'bi bi-robot',             1, 1, 1, 1),
(51, 14, 'manual',    'Manual (User)',20,'warning',   'bi bi-hand-index-thumb',  0, 1, 1, 1),
-- Picklist 15: mail_queue_status
(52, 15, 'pending',   'Pending',           10, 'secondary', 'bi bi-hourglass-split',   1, 1, 1, 1),
(53, 15, 'processing','In Progress',       20, 'info',      'bi bi-arrow-repeat',      0, 1, 1, 1),
(54, 15, 'sent',      'Sent',            30, 'success',   'bi bi-check2-all',        0, 1, 1, 1),
(55, 15, 'failed',    'Error',               40, 'danger',    'bi bi-x-circle',          0, 1, 1, 1),
(56, 15, 'cancelled', 'Cancelled',          50, 'dark',      'bi bi-slash-circle',      0, 1, 1, 1),
-- Picklist 16: mail_queue_priority
(57, 16, 'urgent',    'Urgent (Send Immediately)',10,'danger','bi bi-exclamation-triangle-fill',0,1,1,1),
(58, 16, 'high',      'High',             20, 'warning',   'bi bi-arrow-up-circle',   0, 1, 1, 1),
(59, 16, 'normal',    'Normal',           30, 'primary',   'bi bi-dash-circle',       1, 1, 1, 1),
-- Picklist 17: dns_protocol
(60, 17, 'udp',       'UDP (Port 53)',      10, 'primary',   'bi bi-hdd-network',       1, 1, 1, 1),
(61, 17, 'tcp',       'TCP (Port 53)',      20, 'azure',     'bi bi-arrow-left-right',  0, 1, 1, 1),
(62, 17, 'dot',       'DNS over TLS (DoT 853)',30,'success', 'bi bi-shield-lock',       0, 1, 1, 1),
(63, 17, 'doh',       'DNS over HTTPS (DoH 443)',40,'info',   'bi bi-globe',             0, 1, 1, 1),
-- Picklist 18: relation_view_scope
(64, 18, 'detail',    'Detail View Only',10,'azure','bi bi-eye',           1, 1, 1, 1),
(65, 18, 'edit',      'Edit View Only (Edit)',    20,'warning','bi bi-pencil',      0, 1, 1, 1),
(66, 18, 'all',       'All Views (Detail & Edit)',30,'primary','bi bi-window-stack',0,1,1,1),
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
-- Picklist 150: action_category
(190, 150, 'grid_bulk',     'Bulk Action (DataGrid)',   10, 'primary',   'bi bi-lightning-charge',  1, 1, 1, 1),
(191, 150, 'grid_toolbar',  'DataGrid Toolbar', 20, 'info',      'bi bi-layout-sidebar',    0, 1, 1, 1),
(192, 150, 'record_row',    'Record Row (DataGrid)', 30, 'warning',   'bi bi-list-task',         0, 1, 1, 1),
(193, 150, 'record_detail', 'Detail View', 40, 'secondary', 'bi bi-card-heading',     0, 1, 1, 1),
-- Picklist 151: action_target_type
(194, 151, 'bulk',          'Bulk (Multiple Records)',   10, 'primary',   'bi bi-check2-square',     1, 1, 1, 1),
(195, 151, 'single',        'Single (One Record)', 20, 'secondary', 'bi bi-square',            0, 1, 1, 1),
-- Picklist 80: special_access (0=Blocked/Hidden, 1=Available, 2=Archived, 3=Deleted)
(183, 80, '0', 'Blocked/Hidden', 10, 'secondary', 'bi bi-dash-circle',       0, 1, 1, 1),
(180, 80, '1', 'Available',      20, 'success',   'bi bi-check-circle-fill', 1, 1, 1, 1),
(181, 80, '2', 'Archived',       30, 'warning',   'bi bi-archive-fill',      0, 1, 1, 1),
(182, 80, '3', 'Deleted',        40, 'danger',    'bi bi-trash-fill',        0, 1, 1, 1),
-- Picklist 65: ticket_category
(250, 65, 'hardware', 'Hardware', 10, 'azure',     'bi bi-laptop',      0, 1, 1, 1),
(251, 65, 'software', 'Software', 20, 'success',   'bi bi-code-square', 1, 1, 1, 1),
(6531, 65, 'digital',  'Digitals', 30, 'purple',    'bi bi-cloud-check', 0, 1, 1, 1),
(253, 65, 'billing',  'Billing',  40, 'warning',   'bi bi-receipt',     0, 1, 1, 1),
(254, 65, 'other',    'Other',    50, 'secondary', 'bi bi-three-dots',  0, 1, 1, 1),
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
-- Picklist 66: ticket_channel
(260, 66, 'portal',         'Customer Portal',  10, 'azure',     'bi bi-globe',           1, 1, 1, 1),
(261, 66, 'email',          'Email',            20, 'info',      'bi bi-envelope',        0, 1, 1, 1),
(262, 66, 'phone',          'Phone',            30, 'success',   'bi bi-telephone',       0, 1, 1, 1),
(263, 66, 'chat',           'Chat',             40, 'purple',    'bi bi-chat-dots',       0, 1, 1, 1),
(264, 66, 'in_person',      'In Person',        50, 'yellow',    'bi bi-person-standing', 0, 1, 1, 1),
(265, 66, 'api_monitoring', 'Monitoring / API', 60, 'dark',      'bi bi-cpu',             0, 1, 1, 1),
-- Picklist 67: resolution_code
(270, 67, 'resolved_success', 'Resolved Successfully', 10, 'success',   'bi bi-check-circle',      1, 1, 1, 1),
(271, 67, 'workaround',       'Workaround',            20, 'azure',     'bi bi-wrench-adjustable', 0, 1, 1, 1),
(272, 67, 'cannot_reproduce', 'Unable to reproduce',   30, 'secondary', 'bi bi-question-circle',   0, 1, 1, 1),
-- Picklist 91: user_time_precision
(400, 91, '1',   '1 min',   10, 'secondary', 'bi bi-stopwatch', 0, 1, 1, 1),
(401, 91, '5',   '5 min',   20, 'primary',   'bi bi-stopwatch', 1, 1, 1, 1),
(402, 91, '15',  '15 min',  30, 'warning',   'bi bi-stopwatch', 0, 1, 1, 1),
-- Picklist 161: record_active_status
(1190, 161, 'active',   'Active',   10, 'success', 'bi bi-check-circle', 1, 1, 1, 1),
(1191, 161, 'inactive', 'Inactive', 20, 'warning', 'bi bi-pause-circle', 0, 1, 1, 1),
-- Picklist 170: relation_1m_type
(1001, 170, '1:M',         '1:M (One-to-Many)',          10, 'primary',   'bi bi-arrow-down-right-square', 1, 1, 1, 1),
(1002, 170, 'polymorphic', 'Polymorphic (Multi-Module)', 20, 'purple',    'bi bi-diagram-3',               0, 1, 1, 1),
-- Picklist 171: relation_mm_type
(1003, 171, 'M:M',         'M:M (Many-to-Many)',         10, 'primary',   'bi bi-arrow-left-right',        1, 1, 1, 1),
(1004, 171, 'attributed',  'M:M with Attributes',        20, 'purple',    'bi bi-diagram-3',               0, 1, 1, 1),
-- Picklist 172: system_environment
(1005, 172, 'production',  'Production',                 10, 'success',   'bi bi-shield-check',            1, 1, 1, 1),
(1006, 172, 'staging',     'Staging',                    20, 'warning',   'bi bi-cone-striped',            0, 1, 1, 1),
(1007, 172, 'development', 'Development',                30, 'info',      'bi bi-code-slash',              0, 1, 1, 1),
(1008, 172, 'testing',     'Testing / QA',               40, 'secondary', 'bi bi-bug',                     0, 1, 1, 1),
-- Picklist 173: server_host_type
(1009, 173, 'panel',       'Panel',                      10, 'primary',   'bi bi-hdd-rack',                1, 1, 1, 1),
(1011, 173, 'workspace',         'Workspace',                        30, 'success',   'bi bi-window',
0, 1, 1, 1),
(1192, 173, 'cms',        'CMS',                       35, 'purple',    'bi bi-shop',                    0, 1, 1, 1),
(1012, 173, 'database',    'Database Node (MySQL)',      40, 'azure',     'bi bi-database',                0, 1, 1, 1),
(1013, 173, 'api_gateway', 'API Gateway / Reverse Proxy',50, 'warning',   'bi bi-hdd-network',             0, 1, 1, 1),
-- Picklist 174: prefix_reset_frequency
(1014, 174, 'never',       'Never (Continuous Sequence)',10, 'primary',   'bi bi-infinity',                1, 1, 1, 1),
(1015, 174, 'yearly',      'Yearly (Reset Jan 1st)',     20, 'azure',     'bi bi-calendar',                0, 1, 1, 1),
(1016, 174, 'monthly',     'Monthly (Reset 1st of Month)',30,'info',      'bi bi-calendar-month',          0, 1, 1, 1),
(1017, 174, 'daily',       'Daily (Reset at Midnight)',  40, 'secondary', 'bi bi-calendar-day',            0, 1, 1, 1),
-- Picklist 175: filter_per_page
(1018, 175, '10',          '10 records per page',        10, 'secondary', 'bi bi-list',                    0, 1, 1, 1),
(1019, 175, '15',          '15 records per page',        20, 'secondary', 'bi bi-list',                    0, 1, 1, 1),
(1020, 175, '20',          '20 records per page',        30, 'primary',   'bi bi-list-check',              1, 1, 1, 1),
(1021, 175, '25',          '25 records per page',        40, 'secondary', 'bi bi-list',                    0, 1, 1, 1),
(1022, 175, '50',          '50 records per page',        50, 'info',      'bi bi-list-ol',                 0, 1, 1, 1),
(1023, 175, '100',         '100 records per page',       60, 'warning',   'bi bi-card-list',               0, 1, 1, 1),
-- Picklist 176: module_default_view
(1024, 176, 'list',        'List View (DataGrid)',       10, 'primary',   'bi bi-table',                   1, 1, 1, 1),
(1025, 176, 'grid',        'Grid View (Widgets)',        20, 'azure',     'bi bi-grid-1x2',                0, 1, 1, 1),
(1026, 176, 'calendar',    'Calendar / Schedule',        30, 'info',      'bi bi-calendar3',               0, 1, 1, 1),
(1027, 176, 'kanban',      'Kanban Board',               40, 'purple',    'bi bi-kanban',                  0, 1, 1, 1),
-- Picklist 178: email_encryption
(1031, 178, 'ssl',         'SSL/TLS (Implicit)',         10, 'success',   'bi bi-shield-lock',             1, 1, 1, 1),
(1032, 178, 'tls',         'STARTTLS (Explicit)',        20, 'primary',   'bi bi-shield-check',            0, 1, 1, 1),
(1033, 178, 'none',        'None (Plaintext)',           30, 'danger',    'bi bi-shield-slash',            0, 1, 1, 1),
-- Picklist 179: email_dns_auth_status
(1034, 179, 'valid',       'Valid (Passed)',             10, 'success',   'bi bi-check-circle',            1, 1, 1, 1),
(1035, 179, 'invalid',     'Invalid (Failed)',           20, 'danger',    'bi bi-x-circle',                0, 1, 1, 1),
(1036, 179, 'missing',     'Missing (Not Configured)',   30, 'warning',   'bi bi-dash-circle',             0, 1, 1, 1),
(1037, 179, 'unknown',     'Unknown (Unchecked)',        40, 'secondary', 'bi bi-question-circle',         0, 1, 1, 1),
-- Picklist 180: button_style_class
(1038, 180, 'btn-primary',           'Primary (Solid Blue)',    10, 'primary',   'bi bi-square-fill',      1, 1, 1, 1),
(1039, 180, 'btn-secondary',         'Secondary (Solid Gray)',  20, 'secondary', 'bi bi-square-fill',      0, 1, 1, 1),
(1040, 180, 'btn-success',           'Success (Solid Green)',   30, 'success',   'bi bi-square-fill',      0, 1, 1, 1),
(1041, 180, 'btn-danger',            'Danger (Solid Red)',      40, 'danger',    'bi bi-square-fill',      0, 1, 1, 1),
(1042, 180, 'btn-warning',           'Warning (Solid Yellow)',  50, 'warning',   'bi bi-square-fill',      0, 1, 1, 1),
(1043, 180, 'btn-info',              'Info (Solid Cyan)',       60, 'info',      'bi bi-square-fill',      0, 1, 1, 1),
(1044, 180, 'btn-outline-primary',   'Outline Primary (Blue)',  70, 'primary',   'bi bi-square',           0, 1, 1, 1),
(1045, 180, 'btn-outline-secondary', 'Outline Secondary (Gray)',80, 'secondary', 'bi bi-square',           0, 1, 1, 1),
-- Picklist 181: widget_category
(1046, 181, 'table',       'Data Table',                 10, 'primary',   'bi bi-table',                   1, 1, 1, 1),
(1047, 181, 'chart',       'Analytical Chart',           20, 'azure',     'bi bi-pie-chart',               0, 1, 1, 1),
(18101, 181, 'kpi',        'KPI Summary Card',           25, 'teal',      'bi bi-graph-up-arrow',          0, 1, 1, 1),
(1048, 181, 'metric',      'KPI Metric Stat',            30, 'success',   'bi bi-speedometer',             0, 1, 1, 1),
(18102, 181, 'list',       'Record List',                35, 'indigo',    'bi bi-list-ul',                 0, 1, 1, 1),
(1049, 181, 'html',        'Custom HTML Content',        40, 'info',      'bi bi-code',                    0, 1, 1, 1),
(18103, 181, 'map',        'Interactive Map',            45, 'cyan',      'bi bi-geo-alt',                 0, 1, 1, 1),
(1050, 181, 'calendar',    'Calendar & Schedule',        50, 'warning',   'bi bi-calendar-event',          0, 1, 1, 1),
(1051, 181, 'feed',        'Activity Feed',              60, 'purple',    'bi bi-rss',                     0, 1, 1, 1),
-- Picklist 182: integration_driver
(1052, 182, 'abuseipdb',   'AbuseIPDB (IP Reputation)',  10, 'danger',    'bi bi-shield-x',                1, 1, 1, 1),
(1053, 182, 'ip_api',      'ip-api.com (Geolocation)',   20, 'success',   'bi bi-geo-alt',                 0, 1, 1, 1),
(1054, 182, 'google_maps', 'Google Maps / Geocoding',    30, 'primary',   'bi bi-map',                     0, 1, 1, 1),
(1055, 182, 'openai',      'OpenAI (LLM & Embeddings)',  40, 'purple',    'bi bi-cpu',                     0, 1, 1, 1),
(1056, 182, 'sendgrid',    'SendGrid Mail API',          50, 'azure',     'bi bi-send',                    0, 1, 1, 1),
(1057, 182, 'aws_ses',     'Amazon SES Mail',            60, 'warning',   'bi bi-cloud',                   0, 1, 1, 1),
(1058, 182, 'stripe',        'Stripe Payments',          70, 'info',      'bi bi-credit-card',             0, 1, 1, 1),
(1059, 182, 'gus_bir',       'GUS BIR1 (Regon Database)',80, 'secondary', 'bi bi-building',                0, 1, 1, 1),
(9610, 182, 'osm_geocoding', 'Nominatim / Photon (Geo)', 90, 'teal',      'bi bi-globe-americas',          0, 1, 1, 1),
(9611, 182, 'ksef_v2',       'KSeF 2.0 (FA(3) e-Invoicing)', 95, 'primary', 'bi bi-qr-code-scan',          0, 1, 1, 1),
(9612, 182, 'cert_pl_warnings', 'CERT Polska Warning List v2', 100, 'danger', 'bi bi-shield-exclamation',  0, 1, 1, 1),
(9613, 182, 'dns_rbl',       'DNS RBL / DBL Reputation',   105, 'warning', 'bi bi-hdd-network',            0, 1, 1, 1),
(9614, 182, 'oauth2',        'OAuth 2.0 Mail Provider (XOAUTH2)', 110, 'info', 'bi bi-shield-lock',        0, 1, 1, 1),
(9630, 182, 'nbp_rates_a',   'National Bank of Poland (NBP Table A)', 115, 'success', 'bi bi-bank',        0, 1, 1, 1),
(9631, 182, 'ecb_rates',     'European Central Bank (ECB Daily XML)', 120, 'primary', 'bi bi-bank2',       0, 1, 1, 1),
(9646, 182, 'eu_tedb_vat', 'European Commission TEDB (EU OSS VAT Rates)', 123, 'primary', 'bi bi-percent', 0, 1, 1, 1),
(9632, 182, 'vies_vat',      'EU VIES VAT Registry',       125, 'teal',    'bi bi-building-check',         0, 1, 1, 1),
(9633, 182, 'mf_whitelist',  'MF White List (VAT Registry)', 130, 'teal',  'bi bi-shield-check',           0, 1, 1, 1),
(9634, 182, 'indexnow',      'IndexNow Instant Search Ping', 135, 'azure', 'bi bi-lightning-charge',       0, 1, 1, 1),
(9635, 182, 'ceneo_feed',    'Ceneo XML Catalog Feed',     140, 'warning', 'bi bi-rss',                    0, 1, 1, 1),
(9636, 182, 'google_merchant_feed', 'Google Merchant Center RSS Feed', 145, 'primary', 'bi bi-google',     0, 1, 1, 1),
(9637, 182, 'ai_commerce_feed', 'AI Commerce Product JSON Feed', 150, 'purple', 'bi bi-cpu',               0, 1, 1, 1),
(9647, 182, 'mail_password_api', 'Mail Server Password Change HTTP API', 170, 'primary', 'bi bi-key',      0, 1, 1, 1),
(9657, 182, 'tinyasr_local', 'TinyASR Local Voice-to-Text (On-Device CPU / WASM)', 96, 'teal', 'bi bi-mic', 0, 1, 1, 1),
-- Picklist 183: queue_job_type
(1060, 183, 'data_import', 'Data Import', 10, 'primary', 'bi bi-file-earmark-arrow-up', 1, 1, 1, 1),
(1061, 183, 'picklist_value_reassign', 'Picklist Reassign', 20, 'info', 'bi bi-arrow-repeat', 0, 1, 1, 1),
(1062, 183, 'bulk_action', 'Bulk Record Action', 30, 'warning', 'bi bi-lightning-charge', 0, 1, 1, 1),
(1063, 183, 'report_generation', 'Report Generation', 40, 'azure', 'bi bi-file-earmark-bar-graph', 0, 1, 1, 1),
(1064, 183, 'pdf_export', 'PDF Document Export', 50, 'danger', 'bi bi-file-earmark-pdf', 0, 1, 1, 1),
(1065, 183, 'workflow_run', 'Workflow Execution', 60, 'purple', 'bi bi-diagram-3', 0, 1, 1, 1),
(9648, 183, 'webmail_password_change', 'Mailbox Password Change', 70, 'primary', 'bi bi-key-fill', 0, 1, 1, 1),
(9654, 183, 'dav_push_calendar', 'CalDAV Event Push', 80, 'teal', 'bi bi-calendar-event', 0, 1, 1, 1),
(9655, 183, 'dav_push_contact', 'CardDAV Contact Push', 90, 'teal', 'bi bi-person-vcard', 0, 1, 1, 1),
(9656, 183, 'dav_push_ticket', 'CalDAV Task Push', 95, 'teal', 'bi bi-check2-square', 0, 1, 1, 1),
-- Picklist 184: smtp_port_preset
(1066, 184, '587',         '587 (STARTTLS - Recommended)',10,'primary',   'bi bi-shield-check',            1, 1, 1, 1),
(1067, 184, '465',         '465 (SSL/TLS - Secure)',     20, 'success',   'bi bi-shield-lock',             0, 1, 1, 1),
(1068, 184, '25',          '25 (Plain / Relay)',         30, 'warning',   'bi bi-hdd-network',             0, 1, 1, 1),
(1069, 184, '2525',        '2525 (Alternative Port)',    40, 'secondary', 'bi bi-hdd-network',             0, 1, 1, 1),
-- Picklist 185: imap_port_preset
(1070, 185, '993',         '993 (IMAP SSL/TLS)',         10, 'success',   'bi bi-shield-lock',             1, 1, 1, 1),
(1071, 185, '143',         '143 (IMAP STARTTLS / Plain)',20, 'warning',   'bi bi-shield-check',            0, 1, 1, 1),
-- Picklist 186: dns_port_preset
(1072, 186, '53',          '53 (Standard UDP/TCP)',      10, 'primary',   'bi bi-hdd-network',             1, 1, 1, 1),
(1073, 186, '853',         '853 (DNS over TLS - DoT)',   20, 'success',   'bi bi-shield-lock',             0, 1, 1, 1),
(1074, 186, '443',         '443 (DNS over HTTPS - DoH)', 30, 'azure',     'bi bi-globe',                   0, 1, 1, 1),
-- Picklist 187: http_method_type
(1075, 187, 'GET',         'GET',                        10, 'primary',   'bi bi-arrow-down-circle',       1, 1, 1, 1),
(1076, 187, 'POST',        'POST',                       20, 'success',   'bi bi-plus-circle',             0, 1, 1, 1),
(1077, 187, 'PUT',         'PUT',                        30, 'warning',   'bi bi-pencil-circle',           0, 1, 1, 1),
(1078, 187, 'PATCH',       'PATCH',                      40, 'info',      'bi bi-patch-check',             0, 1, 1, 1),
(1079, 187, 'DELETE',      'DELETE',                     50, 'danger',    'bi bi-trash',                   0, 1, 1, 1),
(1080, 187, 'OPTIONS',     'OPTIONS',                    60, 'secondary', 'bi bi-gear',                    0, 1, 1, 1),
(1081, 187, 'HEAD',        'HEAD',                       70, 'secondary', 'bi bi-eye',                     0, 1, 1, 1),
-- Picklist 188: http_protocol_version
(1082, 188, 'HTTP/1.1',    'HTTP/1.1',                   10, 'secondary', 'bi bi-globe',                   1, 1, 1, 1),
(1083, 188, 'HTTP/2',      'HTTP/2',                     20, 'primary',   'bi bi-lightning',               0, 1, 1, 1),
(1084, 188, 'HTTP/3',      'HTTP/3 (QUIC)',              30, 'success',   'bi bi-lightning-charge',        0, 1, 1, 1),
-- Picklist 189: auth_log_status
(1085, 189, '1',           'Success',                    10, 'success',   'bi bi-check-circle',            1, 1, 1, 1),
(1086, 189, '0',           'Failed',                     20, 'danger',    'bi bi-x-circle',                0, 1, 1, 1),
-- Picklist 190: pdf_template_category
(1092, 190, 'document',    'Official Document',          10, 'primary',   'bi bi-file-earmark-text',       1, 1, 1, 1),
(1093, 190, 'service',     'Service & Support',          20, 'info',      'bi bi-tools',                   0, 1, 1, 1),
(1094, 190, 'sales',       'Sales & CRM',                30, 'success',   'bi bi-currency-dollar',         0, 1, 1, 1),
(1095, 190, 'hr',          'Human Resources',            40, 'warning',   'bi bi-people',                  0, 1, 1, 1),
(1096, 190, 'other',       'Other',                      50, 'secondary', 'bi bi-file-earmark',            0, 1, 1, 1),
-- Picklist 203: auth_method_type
(9832, 203, 'password',      'Password',         10, 'primary',   'bi bi-key',              1, 1, 1, 1),
(9833, 203, 'sso_oidc',      'SSO (OIDC)',       20, 'azure',     'bi bi-cloud-check',      0, 1, 1, 1),
(9834, 203, 'sso_saml',      'SSO (SAML 2.0)',   30, 'indigo',    'bi bi-building-lock',    0, 1, 1, 1),
(9835, 203, 'webauthn',      'Passkey / FIDO2',  40, 'teal',      'bi bi-fingerprint',      0, 1, 1, 1),
(9836, 203, 'impersonation', 'Impersonation',    50, 'warning',   'bi bi-arrow-left-right', 0, 1, 1, 1),
(9837, 203, 'recovery_code', 'Recovery Code',    60, 'danger',    'bi bi-life-preserver',   0, 1, 1, 1),
(20301, 203, 'guest',        'Guest (not signed in)', 70, 'secondary', 'bi bi-person',      0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `picklist_id` = VALUES(`picklist_id`),
 `value` = VALUES(`value`),
 `label` = VALUES(`label`),
 `color` = VALUES(`color`),
 `icon_class` = VALUES(`icon_class`),
 `sort_order` = VALUES(`sort_order`),
 `is_default` = VALUES(`is_default`),
 `is_active` = VALUES(`is_active`);

