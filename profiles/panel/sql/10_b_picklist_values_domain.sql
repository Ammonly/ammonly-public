-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Required Baseline Data: Panel Picklist Values - stored-value parity
-- Options that shipped seeds and services already store; a stored value missing from its dictionary is
-- dropped by enum sanitization on a full-record save (guarded by SeededSingleSelectDictionaryIntegrityIntegrationTest).
-- ============================================================================
INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `is_default`, `is_active`,
 `created_by`, `owner`)
VALUES
-- Picklist 4: menu_type
(40401, 4, 'header', 'Section Header', 40, 'secondary', 'bi bi-type-h3', 0, 1, 1, 1),
(40402, 4, 'link', 'External / Custom Link', 50, 'info', 'bi bi-link-45deg', 0, 1, 1, 1),
(40403, 4, 'divider', 'Horizontal Divider', 60, 'secondary', 'bi bi-hr', 0, 1, 1, 1),
-- Picklist 75: currency (canonical 5-currency baseline across all tiers including standalone shop)
(350, 75, 'PLN', 'PLN', 10, 'azure', 'bi bi-currency-dollar', 1, 1, 1, 1),
(351, 75, 'EUR', 'EUR (€)', 20, 'info', 'bi bi-currency-euro', 0, 1, 1, 1),
(352, 75, 'USD', 'USD ($)', 30, 'success', 'bi bi-currency-dollar', 0, 1, 1, 1),
(353, 75, 'GBP', 'GBP (£)', 40, 'purple', 'bi bi-currency-pound', 0, 1, 1, 1),
(354, 75, 'CHF', 'CHF', 50, 'warning', 'bi bi-cash-coin', 0, 1, 1, 1),
-- Picklist 5: uitype_category
(40501, 5, 'composite', 'Composite', 90, 'azure', 'bi bi-layers', 0, 1, 1, 1),
(40502, 5, 'security', 'Security', 100, 'danger', 'bi bi-shield-lock', 0, 1, 1, 1),
-- Picklist 6: settings_category
(40601, 6, 'ai_assistant', 'AI Assistant', 60, 'purple', 'bi bi-stars', 0, 1, 1, 1),
(40602, 6, 'appearance', 'Appearance', 70, 'purple', 'bi bi-brush', 0, 1, 1, 1),
(40603, 6, 'audit', 'Audit', 80, 'warning', 'bi bi-journal-check', 0, 1, 1, 1),
(40604, 6, 'auth', 'Authentication', 90, 'danger', 'bi bi-key', 0, 1, 1, 1),
(40605, 6, 'cron', 'Background Tasks (CRON)', 100, 'secondary', 'bi bi-clock-history', 0, 1, 1, 1),
(40606, 6, 'debugging', 'Debugging', 110, 'dark', 'bi bi-bug', 0, 1, 1, 1),
(40607, 6, 'engine', 'Engine', 120, 'primary', 'bi bi-cpu', 0, 1, 1, 1),
(40608, 6, 'helpdesk', 'Helpdesk', 130, 'warning', 'bi bi-headset', 0, 1, 1, 1),
(40609, 6, 'legal', 'Legal & Compliance', 140, 'secondary', 'bi bi-bank', 0, 1, 1, 1),
(40610, 6, 'maps', 'Maps & Geocoding', 150, 'teal', 'bi bi-map', 0, 1, 1, 1),
(40611, 6, 'module', 'Module', 160, 'info', 'bi bi-box', 0, 1, 1, 1),
(40612, 6, 'seo', 'SEO', 170, 'success', 'bi bi-search', 0, 1, 1, 1),
(40613, 6, 'session', 'Session', 180, 'azure', 'bi bi-hourglass-split', 0, 1, 1, 1),
(40614, 6, 'shipping', 'Shipping', 190, 'info', 'bi bi-truck', 0, 1, 1, 1),
(40615, 6, 'storefront', 'Storefront', 200, 'success', 'bi bi-shop', 0, 1, 1, 1),
(40616, 6, 'sync', 'Synchronization', 210, 'primary', 'bi bi-arrow-repeat', 0, 1, 1, 1),
(40617, 6, 'ui', 'User Interface', 220, 'purple', 'bi bi-window', 0, 1, 1, 1),
(40618, 6, 'newsletter', 'Newsletter', 230, 'teal', 'bi bi-envelope-paper', 0, 1, 1, 1),
(40619, 6, 'cms', 'CMS', 240, 'success', 'bi bi-globe', 0, 1, 1, 1),
(40620, 6, 'support', 'Support', 250, 'warning', 'bi bi-headset', 0, 1, 1, 1),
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
-- Picklist 65: ticket_category (CRM/Helpdesk license parity)
(252, 65, 'license', 'License', 30, 'purple', 'bi bi-key', 0, 1, 1, 1),
-- Picklist 72: sla_level
(7201, 72, 'no_sla',   'Hidden SLA (Standard / Best Effort)',   10, 'secondary', 'bi bi-dash-circle', 1, 1, 1, 1),
(7202, 72, 'bronze',   'Bronze (Business Days 8-16, NBD)',      20, 'warning',   'bi bi-award',       0, 1, 1, 1),
(7203, 72, 'silver',   'Silver (Business Days 7-19, 4h)',       30, 'info',      'bi bi-award-fill',  0, 1, 1, 1),
(7204, 72, 'gold',     'Gold (24/7 Support, 2h Response)',      40, 'yellow',    'bi bi-star-fill',   0, 1, 1, 1),
(324,  72, 'platinum', 'Platinum (24/7 Support, 15m Response)', 50, 'purple',    'bi bi-gem',         0, 1, 1, 1),
(325,  72, 'custom',   'Custom',                                60, 'azure',     'bi bi-sliders',     0, 1, 1, 1),
-- Picklist 73: support_hours
(7301, 73, 'none',          'No Guaranteed Window',        10, 'secondary', 'bi bi-dash',  1, 1, 1, 1),
(7302, 73, 'business_8_16', 'Business Days 8:00 - 16:00',  20, 'azure',     'bi bi-sun',   0, 1, 1, 1),
(7303, 73, 'extended_7_19', 'Business Days 7:00 - 19:00',  30, 'info',      'bi bi-clock', 0, 1, 1, 1),
(333,  73, '24_7_365',      '24/7/365 Non-stop',           40, 'purple',    'bi bi-stars', 0, 1, 1, 1),
-- Picklist 74: billing_frequency
(340,  74, 'monthly',     'Monthly',       10, 'azure',     'bi bi-calendar-month', 1, 1, 1, 1),
(341,  74, 'quarterly',   'Quarterly',     20, 'info',      'bi bi-calendar3',      0, 1, 1, 1),
(7401, 74, 'semi_annual', 'Semi-annually', 30, 'purple',    'bi bi-calendar-range', 0, 1, 1, 1),
(342,  74, 'yearly',      'Annually',      35, 'success',   'bi bi-calendar-check', 0, 1, 1, 1),
(343,  74, 'annual',      'Annually',      40, 'success',   'bi bi-calendar-check', 0, 1, 1, 1),
(344,  74, 'one_time',    'One-time',      50, 'secondary', 'bi bi-cash',           0, 1, 1, 1),
-- Picklist 190: pdf_template_category
(19001, 190, 'workspace', 'Workspace', 60, 'success', 'bi bi-briefcase', 0, 1, 1, 1),
(19002, 190, 'offer', 'Offer', 70, 'info', 'bi bi-file-earmark-richtext', 0, 1, 1, 1),
(19003, 190, 'order', 'Order', 80, 'primary', 'bi bi-bag-check', 0, 1, 1, 1),
(19004, 190, 'pmo', 'Project Management', 90, 'purple', 'bi bi-kanban', 0, 1, 1, 1),
(19005, 190, 'logistics', 'Logistics & Warehouse', 100, 'teal', 'bi bi-box-seam', 0, 1, 1, 1),
(19006, 190, 'inventory', 'Inventory Count', 110, 'warning', 'bi bi-clipboard-check', 0, 1, 1, 1),
-- Picklist 191: module_tier
(1097, 191, 'panel', 'Panel', 10, 'danger', 'bi bi-shield-lock', 0, 1, 1, 1),
(1099, 191, 'workspace', 'Workspace', 20, 'success', 'bi bi-briefcase', 1, 1, 1, 1),
(1120, 191, 'cms', 'CMS', 30, 'purple', 'bi bi-shop', 0, 1, 1, 1),
-- Picklist 192: auth_failure_reason
(1087, 192, '9', 'Logged in successfully', 10, 'success', 'bi bi-check2-circle', 1, 1, 1, 1),
(1088, 192, '0', 'IP address blocked', 20, 'danger', 'bi bi-shield-slash', 0, 1, 1, 1),
(1089, 192, '1', 'Invalid login or user not found', 30, 'warning', 'bi bi-person-x', 0, 1, 1, 1),
(1090, 192, '2', 'Invalid password', 40, 'danger', 'bi bi-key', 0, 1, 1, 1),
(1091, 192, '3', 'Invalid MFA code', 50, 'warning', 'bi bi-phone', 0, 1, 1, 1),
(1100, 192, '4', 'Account locked (failed attempts)', 60, 'danger', 'bi bi-lock', 0, 1, 1, 1),
(9820, 192, '10', 'Registered & logged in', 70, 'success', 'bi bi-person-plus-fill', 0, 1, 1, 1),
(9821, 192, '11', 'Logged out', 80, 'secondary', 'bi bi-box-arrow-right', 0, 1, 1, 1),
(9822, 192, '5', 'SSO authentication denied', 62, 'danger', 'bi bi-person-slash', 0, 1, 1, 1),
(9823, 192, '6', 'MFA enrollment required', 64, 'warning', 'bi bi-shield-exclamation', 0, 1, 1, 1),
(9824, 192, '12', 'Session expired', 90, 'secondary', 'bi bi-hourglass-bottom', 0, 1, 1, 1),
-- Picklist 202: auth_event_type
(9825, 202, 'login', 'Login', 10, 'primary', 'bi bi-box-arrow-in-right', 1, 1, 1, 1),
(9826, 202, 'logout', 'Logout', 20, 'secondary', 'bi bi-box-arrow-right', 0, 1, 1, 1),
(9827, 202, 'sso_login', 'SSO Login', 30, 'azure', 'bi bi-person-check', 0, 1, 1, 1),
(9828, 202, 'webauthn_login', 'Passkey / WebAuthn', 40, 'teal', 'bi bi-fingerprint', 0, 1, 1, 1),
(9829, 202, 'impersonation_start', 'Impersonation Start', 50, 'warning', 'bi bi-arrow-left-right', 0, 1, 1, 1),
(9830, 202, 'impersonation_stop', 'Impersonation Stop', 60, 'info', 'bi bi-arrow-return-left', 0, 1, 1, 1),
(9831, 202, 'password_reset', 'Password Reset', 70, 'purple', 'bi bi-key', 0, 1, 1, 1),
-- Picklist 204: session_end_reason
(9838, 204, 'active', 'Active', 10, 'success', 'bi bi-record-circle-fill', 1, 1, 1, 1),
(9839, 204, 'logout', 'Logged Out', 20, 'secondary', 'bi bi-box-arrow-right', 0, 1, 1, 1),
(9840, 204, 'idle_timeout', 'Idle Timeout', 30, 'info', 'bi bi-hourglass-split', 0, 1, 1, 1),
(9841, 204, 'absolute_timeout', 'Max Lifetime', 40, 'warning', 'bi bi-stopwatch', 0, 1, 1, 1),
(9842, 204, 'admin_revoked', 'Revoked by Admin', 50, 'danger', 'bi bi-shield-x', 0, 1, 1, 1),
(9843, 204, 'ua_mismatch', 'Security Mismatch', 60, 'danger', 'bi bi-exclamation-octagon', 0, 1, 1, 1),
-- Picklist 205: client_device_type
(9844, 205, 'desktop', 'Desktop', 10, 'primary', 'bi bi-pc-display', 1, 1, 1, 1),
(9845, 205, 'mobile', 'Mobile', 20, 'azure', 'bi bi-phone', 0, 1, 1, 1),
(9846, 205, 'tablet', 'Tablet', 30, 'teal', 'bi bi-tablet', 0, 1, 1, 1),
(9847, 205, 'bot', 'Bot / Crawler', 40, 'warning', 'bi bi-robot', 0, 1, 1, 1),
(9848, 205, 'cli_api', 'API / CLI', 50, 'purple', 'bi bi-terminal', 0, 1, 1, 1),
(9849, 205, 'unknown', 'Unknown', 60, 'secondary', 'bi bi-question-circle', 0, 1, 1, 1),
-- Picklist 206: guest_event_category
(9850, 206, 'page_view', 'Page View', 10, 'primary', 'bi bi-file-earmark-text', 1, 1, 1, 1),
(9851, 206, 'product_view', 'Product View', 20, 'success', 'bi bi-box-seam', 0, 1, 1, 1),
(9852, 206, 'category_view', 'Category View', 30, 'azure', 'bi bi-diagram-3', 0, 1, 1, 1),
(9853, 206, 'kb_view', 'Knowledge Base', 40, 'teal', 'bi bi-journal-bookmark', 0, 1, 1, 1),
(9854, 206, 'search', 'Site Search', 50, 'info', 'bi bi-search', 0, 1, 1, 1),
(9855, 206, 'cart_action', 'Cart Activity', 60, 'purple', 'bi bi-cart3', 0, 1, 1, 1),
(9856, 206, 'auth_page', 'Auth Screen', 70, 'warning', 'bi bi-shield-lock', 0, 1, 1, 1),
(9857, 206, 'public_form', 'Public Form', 80, 'indigo', 'bi bi-ui-checks', 0, 1, 1, 1),
-- Picklist 193: api_status_code
(1101, 193, '200', '200 OK', 10, 'success', 'bi bi-check-circle', 1, 1, 1, 1),
(1102, 193, '201', '201 Created', 20, 'success', 'bi bi-plus-circle', 0, 1, 1, 1),
(1103, 193, '204', '204 No Content', 30, 'info', 'bi bi-dash-circle', 0, 1, 1, 1),
(1104, 193, '302', '302 Redirect', 40, 'primary', 'bi bi-arrow-right-circle', 0, 1, 1, 1),
(1105, 193, '304', '304 Not Modified', 50, 'secondary', 'bi bi-clock', 0, 1, 1, 1),
(1106, 193, '400', '400 Bad Request', 60, 'warning', 'bi bi-exclamation-circle', 0, 1, 1, 1),
(1107, 193, '401', '401 Unauthorized', 70, 'warning', 'bi bi-shield-exclamation', 0, 1, 1, 1),
(1108, 193, '403', '403 Forbidden', 80, 'danger', 'bi bi-shield-slash', 0, 1, 1, 1),
(1109, 193, '404', '404 Not Found', 90, 'warning', 'bi bi-question-circle', 0, 1, 1, 1),
(1110, 193, '422', '422 Validation Error', 100, 'warning', 'bi bi-input-cursor-text', 0, 1, 1, 1),
(1111, 193, '429', '429 Rate Limited', 110, 'danger', 'bi bi-stopwatch', 0, 1, 1, 1),
(1112, 193, '500', '500 Server Error', 120, 'danger', 'bi bi-bug', 0, 1, 1, 1),
(1113, 193, '502', '502 Bad Gateway', 130, 'danger', 'bi bi-hdd-network', 0, 1, 1, 1),
(1114, 193, '503', '503 Unavailable', 140, 'danger', 'bi bi-cone-striped', 0, 1, 1, 1),
-- Picklist 194: api_log_level
(1115, 194, 'info', 'Info', 10, 'info', 'bi bi-info-circle', 1, 1, 1, 1),
(1116, 194, 'warning', 'Warning', 20, 'warning', 'bi bi-exclamation-triangle', 0, 1, 1, 1),
(1117, 194, 'error', 'Error', 30, 'danger', 'bi bi-x-circle', 0, 1, 1, 1),
(1118, 194, 'critical', 'Critical', 40, 'danger', 'bi bi-radioactive', 0, 1, 1, 1),
-- Picklist 160: structure_type
(9501, 160, 'headquarters', 'Headquarters', 10, 'primary', 'bi bi-building', 0, 1, 1, 1),
(9502, 160, 'branch', 'Branch', 20, 'success', 'bi bi-buildings', 0, 1, 1, 1),
(9503, 160, 'affiliate', 'Subsidiary', 30, 'purple', 'bi bi-building-add', 0, 1, 1, 1),
(9504, 160, 'department', 'Department', 40, 'info', 'bi bi-diagram-3', 1, 1, 1, 1),
(9505, 160, 'division', 'Division / Section', 50, 'azure', 'bi bi-diagram-2', 0, 1, 1, 1),
(9506, 160, 'director', 'Directorship', 60, 'warning', 'bi bi-person-badge', 0, 1, 1, 1),
(9507, 160, 'manager', 'Management', 70, 'danger', 'bi bi-person-gear', 0, 1, 1, 1),
(9508, 160, 'team', 'Team', 80, 'primary', 'bi bi-people', 0, 1, 1, 1),
(9509, 160, 'employee', 'Position', 90, 'secondary', 'bi bi-person', 0, 1, 1, 1),
-- Picklist 195: sync_direction
(9601, 195, 'bidirectional', 'Bidirectional (Workspace <-> CMS)', 10, 'primary', 'bi bi-arrow-left-right', 1, 1, 1, 1),
(9602, 195, 'workspace_to_cms', 'One-way (Workspace -> CMS)', 20, 'info', 'bi bi-arrow-right', 0, 1, 1, 1),
(9603, 195, 'cms_to_workspace', 'One-way (CMS -> Workspace)', 30, 'azure', 'bi bi-arrow-left', 0, 1, 1, 1),
-- Picklist 196: sync_conflict_resolution
(9604, 196, 'workspace_wins', 'Workspace Priority (Workspace Wins)', 10, 'success', 'bi bi-shield-check', 1, 1, 1, 1),
(9605, 196, 'cms_wins', 'CMS Priority (CMS Wins)', 20, 'warning', 'bi bi-globe2', 0, 1, 1, 1),
(9606, 196, 'last_write_wins', 'Last Write Wins (LWW)', 30, 'info', 'bi bi-clock-history', 0, 1, 1, 1),
-- Picklist 197: sync_monitor_status
(9607, 197, 'success', 'Success', 10, 'success', 'bi bi-check-circle', 1, 1, 1, 1),
(9608, 197, 'failed', 'Error', 20, 'danger', 'bi bi-x-circle', 0, 1, 1, 1),
(9609, 197, 'skipped', 'Skipped', 30, 'secondary', 'bi bi-dash-circle', 0, 1, 1, 1),
-- Picklist 198: lockout_status
(9801, 198, 'active', 'Active Lockout', 10, 'danger', 'bi bi-shield-lock-fill', 1, 1, 1, 1),
(9802, 198, 'unlocked_by_admin', 'Unlocked by Admin', 20, 'success', 'bi bi-shield-check', 0, 1, 1, 1),
(9803, 198, 'unlocked_by_user', 'Self-Unlocked', 30, 'info', 'bi bi-person-check', 0, 1, 1, 1),
(9804, 198, 'expired', 'Expired', 40, 'secondary', 'bi bi-clock-history', 0, 1, 1, 1),
-- Picklist 199: lockout_type
(9805, 199, 'brute_force', 'Brute Force (Auth / MFA)', 10, 'warning', 'bi bi-key-fill', 0, 1, 1, 1),
(9806, 199, 'ip_abuse', 'IP Address Abuse', 20, 'danger', 'bi bi-hdd-network', 0, 1, 1, 1),
(9807, 199, 'manual_admin', 'Manual Admin Lock', 30, 'purple', 'bi bi-person-fill-lock', 1, 1, 1, 1),
-- Picklist 200: lockout_subject_type
(9808, 200, 'admin', 'Administrator', 10, 'purple', 'bi bi-person-badge-fill', 1, 1, 1, 1),
(9809, 200, 'user', 'User', 20, 'primary', 'bi bi-person-fill', 0, 1, 1, 1),
(9810, 200, 'customer', 'Customer', 30, 'azure', 'bi bi-bag-check-fill', 0, 1, 1, 1),
-- Picklist 201: session_actor_type
(9822, 201, 'guest', 'Guest', 10, 'secondary', 'bi bi-person-dash', 1, 1, 1, 1),
(9823, 201, 'customer', 'Customer', 20, 'azure', 'bi bi-bag-check-fill', 0, 1, 1, 1),
(9824, 201, 'user', 'User', 30, 'primary', 'bi bi-person-fill', 0, 1, 1, 1),
(9825, 201, 'administrator', 'Administrator', 40, 'purple', 'bi bi-person-badge-fill', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `picklist_id` = VALUES(`picklist_id`),
 `value` = VALUES(`value`),
 `label` = VALUES(`label`),
 `color` = VALUES(`color`),
 `icon_class` = VALUES(`icon_class`),
 `sort_order` = VALUES(`sort_order`),
 `is_default` = VALUES(`is_default`),
 `is_active` = VALUES(`is_active`);
