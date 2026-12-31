-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Required Baseline Data: Complete User Picklist Values - Part 2: Domain Picklists
-- ============================================================================
INSERT IGNORE INTO `t2_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `is_default`, `is_active`,
 `created_by`, `owner`)
VALUES
-- Picklist 110: project_status
(500, 110, 'planned',       'Planned',    10, 'info',      'bi bi-calendar-event',      1, 1, 1, 1),
(501, 110, 'in_progress',   'In Progress', 20, 'primary',   'bi bi-play-circle',         0, 1, 1, 1),
(502, 110, 'on_hold',       'On Hold',   30, 'warning',   'bi bi-pause-circle',        0, 1, 1, 1),
(503, 110, 'in_acceptance', 'Pending Approval', 40, 'purple',    'bi bi-clipboard-check',     0, 1, 1, 1),
(504, 110, 'completed',     'Completed',     50, 'success',   'bi bi-check2-circle',       0, 1, 1, 1),
(505, 110, 'cancelled',     'Cancelled',    60, 'secondary', 'bi bi-x-circle',            0, 1, 1, 1),
-- Picklist 111: project_type
(510, 111, 'implementation','Deployment',    10, 'primary',   'bi bi-box-arrow-in-down',   1, 1, 1, 1),
(511, 111, 'maintenance',   'Maintenance',   20, 'info',      'bi bi-tools',               0, 1, 1, 1),
(512, 111, 'internal',      'Internal',   30, 'secondary', 'bi bi-building',            0, 1, 1, 1),
(513, 111, 'rnd',           'R&D',    40, 'warning',   'bi bi-lightbulb',           0, 1, 1, 1),
-- Picklist 112: project_priority
(520, 112, 'low',           'Low',        10, 'secondary', 'bi bi-arrow-down',          0, 1, 1, 1),
(521, 112, 'normal',        'Normal',     20, 'primary',   'bi bi-dash',                1, 1, 1, 1),
(522, 112, 'high',          'High',       30, 'warning',   'bi bi-arrow-up',            0, 1, 1, 1),
(523, 112, 'urgent',        'Urgent',        40, 'danger',    'bi bi-exclamation-triangle',0, 1, 1, 1),
-- Picklist 113: stage_status
(530, 113, 'planned',       'Planned',    10, 'info',      'bi bi-calendar-event',      1, 1, 1, 1),
(531, 113, 'in_progress',   'In Progress', 20, 'primary',   'bi bi-play-circle',         0, 1, 1, 1),
(532, 113, 'on_hold',       'On Hold',   30, 'warning',   'bi bi-pause-circle',        0, 1, 1, 1),
(533, 113, 'in_acceptance', 'Pending Approval', 40, 'purple',    'bi bi-clipboard-check',     0, 1, 1, 1),
(534, 113, 'completed',     'Completed',     50, 'success',   'bi bi-check2-circle',       0, 1, 1, 1),
(535, 113, 'cancelled',     'Cancelled',    60, 'secondary', 'bi bi-x-circle',            0, 1, 1, 1),
-- Picklist 114: stage_type
(540, 114, 'analysis',      'Analysis',      10, 'info',      'bi bi-search',              0, 1, 1, 1),
(541, 114, 'design',        'Design',20, 'azure',     'bi bi-pencil-square',       0, 1, 1, 1),
(542, 114, 'development',   'Development',  30, 'primary',   'bi bi-code-slash',          1, 1, 1, 1),
(543, 114, 'testing',       'Testing & QA',   40, 'warning',   'bi bi-bug',                 0, 1, 1, 1),
(544, 114, 'deployment',    'Deployment',    50, 'danger',    'bi bi-rocket',              0, 1, 1, 1),
(545, 114, 'milestone',     'Milestone',60, 'purple',    'bi bi-flag',                0, 1, 1, 1),
-- Picklist 115: stage_priority
(550, 115, 'low',           'Low',        10, 'secondary', 'bi bi-arrow-down',          0, 1, 1, 1),
(551, 115, 'normal',        'Normal',     20, 'primary',   'bi bi-dash',                1, 1, 1, 1),
(552, 115, 'high',          'High',       30, 'warning',   'bi bi-arrow-up',            0, 1, 1, 1),
(553, 115, 'urgent',        'Urgent',        40, 'danger',    'bi bi-exclamation-triangle',0, 1, 1, 1),
-- Picklist 116: task_status
(560, 116, 'planned',       'Planned',    10, 'info',      'bi bi-calendar-event',      1, 1, 1, 1),
(561, 116, 'in_progress',   'In Progress', 20, 'primary',   'bi bi-play-circle',         0, 1, 1, 1),
(562, 116, 'on_hold',       'On Hold',   30, 'warning',   'bi bi-pause-circle',        0, 1, 1, 1),
(563, 116, 'in_acceptance', 'Pending Approval', 40, 'purple',    'bi bi-clipboard-check',     0, 1, 1, 1),
(564, 116, 'completed',     'Completed',     50, 'success',   'bi bi-check2-circle',       0, 1, 1, 1),
(565, 116, 'cancelled',     'Cancelled',    60, 'secondary', 'bi bi-x-circle',            0, 1, 1, 1),
-- Picklist 117: task_type
(570, 117, 'task',          'Task',      10, 'primary',   'bi bi-check2-square',       1, 1, 1, 1),
(571, 117, 'bug',           'Error',         20, 'danger',    'bi bi-bug',                 0, 1, 1, 1),
(572, 117, 'feature',       'New Feature', 30, 'success',   'bi bi-plus-circle',         0, 1, 1, 1),
(573, 117, 'documentation', 'Documentation', 40, 'info',      'bi bi-file-earmark-text',   0, 1, 1, 1),
(574, 117, 'test',          'Test',         50, 'warning',   'bi bi-ui-checks',           0, 1, 1, 1),
-- Picklist 118: task_priority
(580, 118, 'low',           'Low',        10, 'secondary', 'bi bi-arrow-down',          0, 1, 1, 1),
(581, 118, 'normal',        'Normal',     20, 'primary',   'bi bi-dash',                1, 1, 1, 1),
(582, 118, 'high',          'High',       30, 'warning',   'bi bi-arrow-up',            0, 1, 1, 1),
(583, 118, 'urgent',        'Urgent',        40, 'danger',    'bi bi-exclamation-triangle',0, 1, 1, 1),
-- Picklist 119: work_time_status
(590, 119, 'pending',       'Pending Approval',10, 'warning',   'bi bi-hourglass-split',     1, 1, 1, 1),
(591, 119, 'accepted',      'Accepted',20, 'success',   'bi bi-check2-all',          0, 1, 1, 1),
(592, 119, 'rejected',      'Rejected',    30, 'danger',    'bi bi-x-circle',            0, 1, 1, 1),
-- Picklist 120: work_time_type
(600, 120, 'work',          'Regular Hours',   10, 'primary',   'bi bi-clock',               1, 1, 1, 1),
(601, 120, 'overtime',      'Overtime',      20, 'warning',   'bi bi-clock-history',       0, 1, 1, 1),
(602, 120, 'break',         'Break',         30, 'secondary', 'bi bi-cup-hot',             0, 1, 1, 1),
(603, 120, 'business_trip', 'Business Trip',          40, 'info',      'bi bi-car-front',           0, 1, 1, 1),
(604, 120, 'vacation',      'Vacation Leave',           50, 'success',   'bi bi-sun',                 0, 1, 1, 1),
(605, 120, 'unpaid_leave',  'Unpaid Leave', 60, 'dark',      'bi bi-calendar-x',          0, 1, 1, 1),
(606, 120, 'sick_leave',    'Sick Leave',      70, 'danger',    'bi bi-bandaid',             0, 1, 1, 1),
-- Picklist 92: user_all_day_hours
(610, 92, '4',  '4h',  10, 'secondary', 'bi bi-clock', 0, 1, 1, 1),
(611, 92, '8',  '8h',  20, 'primary',   'bi bi-clock', 1, 1, 1, 1),
(612, 92, '12', '12h', 30, 'info',      'bi bi-clock', 0, 1, 1, 1),
(613, 92, '16', '16h', 40, 'warning',   'bi bi-clock', 0, 1, 1, 1),
-- Picklist 161: record_active_status (unique non-overlapping PKs)
(1190, 161, 'active',   'Active',      10, 'success',   'bi bi-check-circle',      1, 1, 1, 1),
(1191, 161, 'inactive', 'Inactive',    20, 'warning',   'bi bi-pause-circle',      0, 1, 1, 1),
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
-- Picklist 191: module_tier
(1097, 191, 'panel',       'Panel',                      10, 'danger',    'bi bi-shield-lock',             0, 1, 1, 1),
(1099, 191, 'workspace',         'Workspace',                        20, 'success',   'bi bi-briefcase',
1, 1, 1, 1),
(1120, 191, 'cms',        'CMS',                       30, 'purple',    'bi bi-shop',                    0, 1, 1, 1),
-- Picklist 192: auth_failure_reason
(1087, 192, '9',           'Logged in successfully',     10, 'success',   'bi bi-check2-circle',           1, 1, 1, 1),
(1088, 192, '0',           'IP address blocked',         20, 'danger',    'bi bi-shield-slash',            0, 1, 1, 1),
(1089, 192, '1',           'Invalid login or user not found', 30, 'warning', 'bi bi-person-x',             0, 1, 1, 1),
(1090, 192, '2',           'Invalid password',           40, 'danger',    'bi bi-key',                     0, 1, 1, 1),
(1091, 192, '3',           'Invalid MFA code',           50, 'warning',   'bi bi-phone',                   0, 1, 1, 1),
(1100, 192, '4',           'Account locked (failed attempts)', 60, 'danger', 'bi bi-lock',                 0, 1, 1, 1),
-- Picklist 193: api_status_code
(1101, 193, '200',         '200 OK',                     10, 'success',   'bi bi-check-circle',            1, 1, 1, 1),
(1102, 193, '201',         '201 Created',                20, 'success',   'bi bi-plus-circle',             0, 1, 1, 1),
(1103, 193, '204',         '204 No Content',             30, 'info',      'bi bi-dash-circle',             0, 1, 1, 1),
(1104, 193, '302',         '302 Redirect',               40, 'primary',   'bi bi-arrow-right-circle',      0, 1, 1, 1),
(1105, 193, '304',         '304 Not Modified',           50, 'secondary', 'bi bi-clock',                   0, 1, 1, 1),
(1106, 193, '400',         '400 Bad Request',            60, 'warning',   'bi bi-exclamation-circle',      0, 1, 1, 1),
(1107, 193, '401',         '401 Unauthorized',           70, 'warning',   'bi bi-shield-exclamation',      0, 1, 1, 1),
(1108, 193, '403',         '403 Forbidden',              80, 'danger',    'bi bi-shield-slash',            0, 1, 1, 1),
(1109, 193, '404',         '404 Not Found',              90, 'warning',   'bi bi-question-circle',         0, 1, 1, 1),
(1110, 193, '422',         '422 Validation Error',      100, 'warning',   'bi bi-input-cursor-text',       0, 1, 1, 1),
(1111, 193, '429',         '429 Rate Limited',          110, 'danger',    'bi bi-stopwatch',               0, 1, 1, 1),
(1112, 193, '500',         '500 Server Error',          120, 'danger',    'bi bi-bug',                     0, 1, 1, 1),
(1113, 193, '502',         '502 Bad Gateway',           130, 'danger',    'bi bi-hdd-network',             0, 1, 1, 1),
(1114, 193, '503',         '503 Unavailable',           140, 'danger',    'bi bi-cone-striped',            0, 1, 1, 1),
-- Picklist 194: api_log_level
(1115, 194, 'info',        'Info',                       10, 'info',      'bi bi-info-circle',             1, 1, 1, 1),
(1116, 194, 'warning',     'Warning',                    20, 'warning',   'bi bi-exclamation-triangle',    0, 1, 1, 1),
(1117, 194, 'error',       'Error',                      30, 'danger',    'bi bi-x-circle',                0, 1, 1, 1),
(1118, 194, 'critical',    'Critical',                   40, 'danger',    'bi bi-radioactive',             0, 1, 1, 1),
-- Picklist 160: structure_type
(9501, 160, 'headquarters', 'Headquarters',               10, 'primary',   'bi bi-building',                0, 1, 1, 1),
(9502, 160, 'branch',       'Branch',                20, 'success',   'bi bi-buildings',               0, 1, 1, 1),
(9503, 160, 'affiliate',    'Subsidiary',                  30, 'purple',    'bi bi-building-add',            0, 1, 1,
 1),
(9504, 160, 'department',   'Department',                  40, 'info',      'bi bi-diagram-3',               1, 1, 1,
 1),
(9505, 160, 'division',     'Division / Section',          50, 'azure',     'bi bi-diagram-2',               0, 1, 1,
 1),
(9506, 160, 'director',     'Directorship',               60, 'warning',   'bi bi-person-badge',            0, 1, 1, 1),
(9507, 160, 'manager',      'Management',           70, 'danger',    'bi bi-person-gear',             0, 1, 1, 1),
(9508, 160, 'team',         'Team',                 80, 'primary',   'bi bi-people',                  0, 1, 1, 1),
(9509, 160, 'employee',     'Position',             90, 'secondary', 'bi bi-person',                  0, 1, 1, 1);

-- ============================================================================
-- Stored-value parity with the Panel dictionary
-- Options that shipped seeds and services already store; a stored value missing from its dictionary is
-- dropped by enum sanitization on a full-record save (guarded by SeededSingleSelectDictionaryIntegrityIntegrationTest).
-- ============================================================================
INSERT INTO `t2_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `is_default`, `is_active`,
 `created_by`, `owner`)
VALUES
-- Picklist 4: menu_type
(40401, 4, 'header', 'Section Header', 40, 'secondary', 'bi bi-type-h3', 0, 1, 1, 1),
(40402, 4, 'link', 'External / Custom Link', 50, 'info', 'bi bi-link-45deg', 0, 1, 1, 1),
(40403, 4, 'divider', 'Horizontal Divider', 60, 'secondary', 'bi bi-hr', 0, 1, 1, 1),
-- Picklist 75: currency
(354, 75, 'CHF', 'CHF', 50, 'warning', 'bi bi-cash-coin', 0, 1, 1, 1),
-- Picklist 5: uitype_category
(40501, 5, 'composite', 'Composite', 90, 'azure', 'bi bi-layers', 0, 1, 1, 1),
(40502, 5, 'security', 'Security', 100, 'danger', 'bi bi-shield-lock', 0, 1, 1, 1),
-- Picklist 8: user_locale
(40801, 8, 'de', 'German (DE)', 30, 'warning', 'bi bi-translate', 0, 1, 1, 1),
(40802, 8, 'pl-PL', 'Polish (Poland)', 40, 'danger', 'bi bi-translate', 0, 1, 1, 1),
(40803, 8, 'en-US', 'English (United States)', 50, 'primary', 'bi bi-translate', 0, 1, 1, 1),
-- Picklist 150: action_category
(15001, 150, 'system', 'System', 50, 'dark', 'bi bi-gear', 0, 1, 1, 1),
(15002, 150, 'helpdesk', 'Helpdesk', 60, 'warning', 'bi bi-headset', 0, 1, 1, 1),
(15003, 150, 'storefront', 'Storefront', 70, 'success', 'bi bi-shop', 0, 1, 1, 1),
(15004, 150, 'webmail', 'Webmail', 80, 'info', 'bi bi-envelope', 0, 1, 1, 1),
(15005, 150, 'grid_widget', 'Grid & Dashboard Widgets', 90, 'primary', 'bi bi-grid-1x2', 0, 1, 1, 1),
-- Picklist 151: action_target_type
(15101, 151, 'global', 'Global (No Record)', 30, 'info', 'bi bi-globe', 0, 1, 1, 1),
-- Picklist 176: module_default_view
(17601, 176, 'tree', 'Tree View (Hierarchy)', 50, 'teal', 'bi bi-diagram-3', 0, 1, 1, 1),
(17602, 176, 'dashboard', 'Dashboard', 60, 'purple', 'bi bi-speedometer2', 0, 1, 1, 1),
-- Picklist 180: button_style_class
(18001, 180, 'btn-outline-success', 'Outline Success (Green)', 90, 'success', 'bi bi-square', 0, 1, 1, 1),
(18002, 180, 'btn-outline-danger', 'Outline Danger (Red)', 100, 'danger', 'bi bi-square', 0, 1, 1, 1),
(18003, 180, 'btn-outline-warning', 'Outline Warning (Yellow)', 110, 'warning', 'bi bi-square', 0, 1, 1, 1),
(18004, 180, 'btn-outline-info', 'Outline Info (Cyan)', 120, 'info', 'bi bi-square', 0, 1, 1, 1),
(18005, 180, 'btn-outline-dark', 'Outline Dark', 130, 'dark', 'bi bi-square', 0, 1, 1, 1),
(18006, 180, 'dropdown-item text-success', 'Dropdown Item (Green)', 140, 'success', 'bi bi-list', 0, 1, 1, 1),
(18007, 180, 'dropdown-item text-warning', 'Dropdown Item (Yellow)', 150, 'warning', 'bi bi-list', 0, 1, 1, 1),
-- Picklist 181: widget_category
(18104, 181, 'security', 'Security', 70, 'danger', 'bi bi-shield-lock', 0, 1, 1, 1),
-- Picklist 190: pdf_template_category
(19001, 190, 'workspace', 'Workspace', 60, 'success', 'bi bi-briefcase', 0, 1, 1, 1),
(19002, 190, 'offer', 'Offer', 70, 'info', 'bi bi-file-earmark-richtext', 0, 1, 1, 1),
(19003, 190, 'order', 'Order', 80, 'primary', 'bi bi-bag-check', 0, 1, 1, 1),
(19004, 190, 'pmo', 'Project Management', 90, 'purple', 'bi bi-kanban', 0, 1, 1, 1),
(19005, 190, 'logistics', 'Logistics & Warehouse', 100, 'teal', 'bi bi-box-seam', 0, 1, 1, 1),
(19006, 190, 'inventory', 'Inventory Count', 110, 'warning', 'bi bi-clipboard-check', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `picklist_id` = VALUES(`picklist_id`),
 `value` = VALUES(`value`),
 `label` = VALUES(`label`),
 `color` = VALUES(`color`),
 `icon_class` = VALUES(`icon_class`),
 `sort_order` = VALUES(`sort_order`),
 `is_default` = VALUES(`is_default`),
 `is_active` = VALUES(`is_active`);
