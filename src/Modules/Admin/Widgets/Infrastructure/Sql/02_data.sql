-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- System Core Baseline Data: Universal Grid Widgets Catalog (p_core_widget_records)
-- Profile-agnostic, central definition of universal & 4-tier telemetry widgets.
-- ============================================================================

INSERT INTO `p_core_widget_records`
(`id`, `name`, `label`, `category`, `handler_class`, `default_w`, `default_h`,
 `min_w`, `max_w`, `min_h`, `max_h`, `is_resizable`, `is_movable`, `is_active`, `is_system`,
 `target_tier`, `allowed_modules`, `description`, `default_params`, `created_by`, `owner`)
VALUES
(1, 'current_calendar_events', 'Current events', 'list',
 'App\\Modules\\Calendar\\Infrastructure\\Widget\\CurrentEventsWidgetRenderer', 6, 5, 4, 12, 3, 10, 1, 1, 1, 1,
 'all', '["calendar"]', 'Scheduled and ongoing meetings and tasks in the calendar',
 '{"icon":"bi bi-calendar-check","badge_class":"bg-primary text-white","default_active":true}', 1, 1),
(2, 'overdue_calendar_events', 'Overdue events', 'list',
 'App\\Modules\\Calendar\\Infrastructure\\Widget\\OverdueEventsWidgetRenderer', 6, 5, 4, 12, 3, 10, 1, 1, 1, 1,
 'all', '["calendar"]', 'Overdue tasks and events past their deadline',
 '{"icon":"bi bi-exclamation-triangle-fill","badge_class":"bg-danger text-white","default_active":true}', 1, 1),
(7, 'custom_chart', 'Analytical Chart', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 4, 4, 3, 12, 3, 12, 1, 1, 1, 1,
 'all', NULL, 'Interactive analytical chart (bar, line, pie, doughnut)',
 '{"type":"chart","chart_type":"bar"}', 1, 1),
(8, 'custom_list', 'Record List', 'list',
 'App\\Core\\Grid\\Widget\\ListWidgetRenderer', 4, 4, 3, 12, 3, 12, 1, 1, 1, 1,
 'all', NULL, 'List of module records based on a saved filter',
 '{"type":"list","limit":5}', 1, 1),
(9, 'custom_map', 'Interactive Point Map', 'map',
 'App\\Core\\Grid\\Widget\\MapWidgetRenderer', 4, 4, 3, 12, 3, 12, 1, 1, 1, 1,
 'all', NULL, 'Geographic visualization of record locations and relations on an interactive map',
 '{"source_module":"","geo_source":"direct","limit":250,"initial_zoom":6}', 1, 1),
(10, 'custom_kpi', 'KPI Metric Card', 'kpi',
 'App\\Core\\Grid\\Widget\\KpiSummaryWidgetRenderer', 3, 3, 3, 12, 2, 6, 1, 1, 1, 1,
 'all', NULL, 'Single KPI counter or average with period-over-period delta and list drill-down',
 '{"type":"kpi","metric_type":"count","date_range":"30d"}', 1, 1),
(11, 'filter_mini_list', 'Saved Filter Mini List', 'list',
 'App\\Core\\Grid\\Widget\\FilterMiniListWidget', 6, 5, 3, 12, 3, 12, 1, 1, 1, 1,
 'all', NULL, 'Live mini-list of records sourced from any saved filter with record quick links',
 '{"type":"list","limit":10}', 1, 1),
(12, 'filter_chart', 'Saved Filter Chart', 'chart',
 'App\\Core\\Grid\\Widget\\FilterChartWidget', 6, 5, 3, 12, 3, 12, 1, 1, 1, 1,
 'all', NULL, 'Bar, pie, funnel, or line chart aggregating records from any saved filter',
 '{"type":"chart","chart_type":"bar","metric_type":"count","date_range":"all"}', 1, 1),
(20, 'shop_conversion_funnel', 'Storefront Conversion Funnel', 'kpi',
 'App\\Modules\\Shop\\Presentation\\Widgets\\StorefrontConversionFunnelWidgetRenderer', 6, 4, 4, 12, 3, 8, 1, 1, 1, 1,
 'shop', '["orders","carts"]', 'First-party storefront conversion funnel (Catalog -> Carts -> Orders -> Paid)',
 '{"date_range":"30d"}', 1, 1),
(21, 'shop_zero_result_searches', 'Storefront Zero-Result Searches', 'list',
 'App\\Modules\\Shop\\Presentation\\Widgets\\StorefrontZeroResultSearchWidgetRenderer', 6, 4, 4, 12, 3, 8, 1, 1, 1, 1,
 'shop', '["products"]', 'Top storefront customer search queries returning zero catalog results',
 '{"limit":8}', 1, 1),
(22, 'process_rhythm_assistant', 'Process Rhythm Assistant', 'kpi',
 'App\\Core\\Grid\\Widget\\ProcessRhythmWidgetRenderer', 6, 5, 4, 12, 3, 10, 1, 1, 1, 1,
 'all', NULL, 'Actionable process hygiene assistant surfacing overdue stage SLAs and missing follow-ups',
 '{"limit":6}', 1, 1),
(23, 'process_analytics_chart', 'Process Analytics & Forecast', 'chart',
 'App\\Core\\Grid\\Widget\\ProcessAnalyticsWidgetRenderer', 6, 5, 4, 12, 4, 12, 1, 1, 1, 1,
 'all', NULL, 'Weighted pipeline forecast, quota attainment, funnel velocity, and transition reason analytics',
 '{"module":"system_modules","mode":"weighted_forecast"}', 1, 1),
(30, 'stats_active_sessions_kpi', 'Active Sessions Now', 'kpi',
 'App\\Core\\Grid\\Widget\\KpiSummaryWidgetRenderer', 3, 3, 3, 6, 2, 5, 1, 1, 1, 1,
 'all', '["logs_sessions","users","system_users"]',
 'Currently active authenticated user sessions in this tier',
 CONCAT(
     '{"source_module":"logs_sessions","metric_type":"count","date_range":"all",',
     '"icon":"bi bi-broadcast text-success","column_filters":{"ended_at":"@null"}}'
 ), 1, 1),
(31, 'stats_unique_logins_kpi', 'Unique Logged-In Users (30d)', 'kpi',
 'App\\Core\\Grid\\Widget\\KpiSummaryWidgetRenderer', 3, 3, 3, 6, 2, 5, 1, 1, 1, 1,
 'all', '["logs_auth","users","system_users"]',
 'Distinct users who signed in successfully during the selected period',
 CONCAT(
     '{"source_module":"logs_auth","metric_type":"count_distinct","metric_field":"user_id",',
     '"date_range":"30d","date_field":"created_at","icon":"bi bi-person-check-fill text-primary",',
     '"column_filters":{"status":"1"}}'
 ), 1, 1),
(32, 'stats_failed_logins_kpi', 'Failed Login Attempts (30d)', 'kpi',
 'App\\Core\\Grid\\Widget\\KpiSummaryWidgetRenderer', 3, 3, 3, 6, 2, 5, 1, 1, 1, 1,
 'all', '["logs_auth"]',
 'Rejected authentication attempts across passwords, MFA, and rate limits',
 CONCAT(
     '{"source_module":"logs_auth","metric_type":"count","date_range":"30d","date_field":"created_at",',
     '"invert_delta":true,"icon":"bi bi-shield-exclamation text-danger",',
     '"column_filters":{"status":"0"}}'
 ), 1, 1),
(33, 'stats_avg_session_duration_kpi', 'Average Session Duration', 'kpi',
 'App\\Core\\Grid\\Widget\\KpiSummaryWidgetRenderer', 3, 3, 3, 6, 2, 5, 1, 1, 1, 1,
 'all', '["logs_sessions"]',
 'Average duration of completed user sessions in this tier',
 CONCAT(
     '{"source_module":"logs_sessions","metric_type":"avg","metric_field":"duration_seconds","unit":"s",',
     '"date_range":"30d","date_field":"ended_at","icon":"bi bi-stopwatch text-info",',
     '"column_filters":{"ended_at":"@not_null"}}'
 ), 1, 1),
(34, 'stats_mfa_logins_kpi', 'MFA-Verified Logins (30d)', 'kpi',
 'App\\Core\\Grid\\Widget\\KpiSummaryWidgetRenderer', 3, 3, 3, 6, 2, 5, 1, 1, 1, 1,
 'all', '["logs_auth"]',
 'Successful sign-ins verified with a second factor (TOTP, WebAuthn, or recovery code)',
 CONCAT(
     '{"source_module":"logs_auth","metric_type":"count","date_range":"30d","date_field":"created_at",',
     '"icon":"bi bi-shield-lock-fill text-success","column_filters":{"status":"1","mfa_used":"1"}}'
 ), 1, 1),
(35, 'stats_guest_visits_kpi', 'Guest Visits (30d)', 'kpi',
 'App\\Core\\Grid\\Widget\\KpiSummaryWidgetRenderer', 3, 3, 3, 6, 2, 5, 1, 1, 1, 1,
 'all', '["logs_audit_guest"]',
 'Unauthenticated human page visits recorded in this tier (excluding bots)',
 CONCAT(
     '{"source_module":"logs_audit_guest","metric_type":"count","date_range":"30d",',
     '"date_field":"created_at","icon":"bi bi-eye-fill text-warning","column_filters":{"is_bot":"0"}}'
 ), 1, 1),
(36, 'stats_logins_timeline_chart', 'Logins Over Time (Success vs Failed)', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 6, 4, 4, 12, 3, 10, 1, 1, 1, 1,
 'all', '["logs_auth"]',
 'Daily timeline comparing successful sign-ins against failed login attempts',
 CONCAT(
     '{"source_module":"logs_auth","chart_type":"area","group_by_field":"created_at","date_interval":"day",',
     '"comparison_mode":"sub_group","split_by_field":"status","date_range":"30d","date_field":"created_at"}'
 ), 1, 1),
(37, 'stats_auth_failure_reasons_chart', 'Failed Logins by Reason', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 6, 4, 4, 12, 3, 10, 1, 1, 1, 1,
 'all', '["logs_auth"]',
 'Breakdown of failed sign-ins by reason (bad password, invalid MFA, locked account, rate limit)',
 CONCAT(
     '{"source_module":"logs_auth","chart_type":"doughnut","group_by_field":"failure_reason",',
     '"date_range":"30d","date_field":"created_at","column_filters":{"status":"0"}}'
 ), 1, 1),
(38, 'stats_auth_methods_chart', 'Logins by Authentication Method', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 4, 4, 3, 12, 3, 10, 1, 1, 1, 1,
 'all', '["logs_auth"]',
 'Share of password, TOTP, Passkey/WebAuthn, and SSO sign-ins',
 CONCAT(
     '{"source_module":"logs_auth","chart_type":"doughnut","group_by_field":"auth_method",',
     '"date_range":"30d","date_field":"created_at","column_filters":{"status":"1"}}'
 ), 1, 1),
(39, 'stats_logins_peak_hours_chart', 'Peak Login Hours (00:00-23:00)', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 6, 4, 4, 12, 3, 10, 1, 1, 1, 1,
 'all', '["logs_auth"]',
 'Hourly distribution of successful user sign-ins across the day',
 CONCAT(
     '{"source_module":"logs_auth","chart_type":"bar","group_by_field":"created_at","date_interval":"hour",',
     '"date_range":"30d","date_field":"created_at","column_filters":{"status":"1"}}'
 ), 1, 1),
(40, 'stats_top_active_users_chart', 'Most Active Logged-In Users', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 6, 4, 4, 12, 3, 10, 1, 1, 1, 1,
 'all', '["logs_auth","users","system_users"]',
 'Ranking of users with the highest number of sign-ins in this tier',
 CONCAT(
     '{"source_module":"logs_auth","chart_type":"horizontal_bar","group_by_field":"user_id",',
     '"label_mode":"avatar","date_range":"30d","date_field":"created_at",',
     '"column_filters":{"status":"1","user_id":"@not_null"}}'
 ), 1, 1),
(41, 'stats_session_end_reasons_chart', 'Sessions by Termination Reason', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 4, 4, 3, 12, 3, 10, 1, 1, 1, 1,
 'all', '["logs_sessions"]',
 'How user sessions ended: explicit logout, idle expiry, admin revoke, or rotation',
 CONCAT(
     '{"source_module":"logs_sessions","chart_type":"pie","group_by_field":"end_reason",',
     '"date_range":"30d","date_field":"ended_at","column_filters":{"ended_at":"@not_null"}}'
 ), 1, 1),
(42, 'stats_devices_breakdown_chart', 'Sessions by Device Type', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 4, 4, 3, 12, 3, 10, 1, 1, 1, 1,
 'all', '["logs_sessions"]',
 'Desktop, mobile, tablet, API client, and bot session share',
 CONCAT(
     '{"source_module":"logs_sessions","chart_type":"doughnut","group_by_field":"device_type",',
     '"date_range":"30d","date_field":"created_at"}'
 ), 1, 1),
(43, 'stats_browsers_breakdown_chart', 'Logins by Browser Family', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 4, 4, 3, 12, 3, 10, 1, 1, 1, 1,
 'all', '["logs_auth"]',
 'Browser family breakdown of successful sign-ins',
 CONCAT(
     '{"source_module":"logs_auth","chart_type":"horizontal_bar","group_by_field":"browser_family",',
     '"date_range":"30d","date_field":"created_at","column_filters":{"status":"1"}}'
 ), 1, 1),
(44, 'stats_os_breakdown_chart', 'Logins by Operating System', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 4, 4, 3, 12, 3, 10, 1, 1, 1, 1,
 'all', '["logs_auth"]',
 'Operating system breakdown of successful sign-ins',
 CONCAT(
     '{"source_module":"logs_auth","chart_type":"horizontal_bar","group_by_field":"os_family",',
     '"date_range":"30d","date_field":"created_at","column_filters":{"status":"1"}}'
 ), 1, 1),
(45, 'stats_countries_geo_chart', 'Logins by Country (GeoIP)', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 6, 4, 4, 12, 3, 10, 1, 1, 1, 1,
 'all', '["logs_auth"]',
 'Geographic distribution of successful sign-ins by ISO country code',
 CONCAT(
     '{"source_module":"logs_auth","chart_type":"horizontal_bar","group_by_field":"country_code",',
     '"date_range":"30d","date_field":"created_at",',
     '"column_filters":{"status":"1","country_code":"@not_null"}}'
 ), 1, 1),
(46, 'stats_crm_logins_by_structure_chart', 'CRM Logins by Organization Unit', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 6, 4, 4, 12, 3, 10, 1, 1, 1, 1,
 'crm', '["logs_auth","users"]',
 'Sign-in activity grouped by CRM user department / organization structure',
 CONCAT(
     '{"source_module":"logs_auth","chart_type":"bar","group_by_field":"rel:user_id.structure_id",',
     '"date_range":"30d","date_field":"created_at","column_filters":{"status":"1","user_id":"@not_null"}}'
 ), 1, 1),
(47, 'stats_panel_logins_by_structure_chart', 'Panel Logins by Organization Unit', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 6, 4, 4, 12, 3, 10, 1, 1, 1, 1,
 'panel', '["logs_auth","system_users"]',
 'Control-plane sign-in activity grouped by administrator organization unit',
 CONCAT(
     '{"source_module":"logs_auth","chart_type":"bar","group_by_field":"rel:user_id.structure_id",',
     '"date_range":"30d","date_field":"created_at","column_filters":{"status":"1","user_id":"@not_null"}}'
 ), 1, 1),
(48, 'stats_helpdesk_logins_by_company_chart', 'Portal Logins by Customer Company', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 6, 4, 4, 12, 3, 10, 1, 1, 1, 1,
 'helpdesk', '["logs_auth","users"]',
 'Helpdesk support portal sign-ins grouped by customer company',
 CONCAT(
     '{"source_module":"logs_auth","chart_type":"horizontal_bar","group_by_field":"rel:user_id.company_id",',
     '"date_range":"30d","date_field":"created_at","column_filters":{"status":"1","user_id":"@not_null"}}'
 ), 1, 1),
(49, 'stats_shop_logins_by_account_type_chart', 'Storefront Logins: B2C vs B2B Customers', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 6, 4, 4, 12, 3, 10, 1, 1, 1, 1,
 'shop', '["logs_auth","users"]',
 'Storefront customer sign-ins split between individual B2C and business B2B accounts',
 CONCAT(
     '{"source_module":"logs_auth","chart_type":"doughnut","group_by_field":"rel:user_id.account_type",',
     '"date_range":"30d","date_field":"created_at","column_filters":{"status":"1","user_id":"@not_null"}}'
 ), 1, 1),
(50, 'stats_guest_categories_chart', 'Guest Traffic by Page Category', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 6, 4, 4, 12, 3, 10, 1, 1, 1, 1,
 'all', '["logs_audit_guest"]',
 'Unauthenticated visitor activity grouped by route category (login, storefront, catalog, cart, portal)',
 CONCAT(
     '{"source_module":"logs_audit_guest","chart_type":"doughnut","group_by_field":"event_category",',
     '"date_range":"30d","date_field":"created_at","column_filters":{"is_bot":"0"}}'
 ), 1, 1),
(51, 'stats_guest_top_paths_chart', 'Top Visited Public Pages (Guests)', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 6, 4, 4, 12, 3, 10, 1, 1, 1, 1,
 'all', '["logs_audit_guest"]',
 'Most frequently visited public URLs by unauthenticated visitors',
 CONCAT(
     '{"source_module":"logs_audit_guest","chart_type":"horizontal_bar","group_by_field":"request_path",',
     '"date_range":"30d","date_field":"created_at","column_filters":{"is_bot":"0"}}'
 ), 1, 1),
(52, 'stats_guest_referrers_chart', 'External Traffic Sources (Referrer Hosts)', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 4, 4, 3, 12, 3, 10, 1, 1, 1, 1,
 'all', '["logs_audit_guest"]',
 'Top external referrer domains bringing unauthenticated visitors',
 CONCAT(
     '{"source_module":"logs_audit_guest","chart_type":"horizontal_bar","group_by_field":"referrer_host",',
     '"date_range":"30d","date_field":"created_at",',
     '"column_filters":{"is_bot":"0","referrer_host":"@not_null"}}'
 ), 1, 1),
(53, 'stats_guest_bots_vs_humans_chart', 'Guest Traffic: Human Visitors vs Bots', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 4, 4, 3, 12, 3, 10, 1, 1, 1, 1,
 'all', '["logs_audit_guest"]',
 'Proportion of human guest requests versus automated crawlers and bots',
 CONCAT(
     '{"source_module":"logs_audit_guest","chart_type":"doughnut","group_by_field":"is_bot",',
     '"date_range":"30d","date_field":"created_at"}'
 ), 1, 1),
(54, 'stats_live_sessions_list', 'Live Active User Sessions', 'list',
 'App\\Core\\Grid\\Widget\\ListWidgetRenderer', 6, 4, 4, 12, 3, 10, 1, 1, 1, 1,
 'all', '["logs_sessions","users","system_users"]',
 'Real-time list of currently open user sessions in this tier',
 '{"source_module":"logs_sessions","limit":8,"column_filters":{"ended_at":"@null"}}',
 1, 1),
(55, 'stats_geo_ip_map', 'Geographic Map of Logins (GeoIP)', 'map',
 'App\\Core\\Grid\\Widget\\MapWidgetRenderer', 6, 5, 4, 12, 3, 10, 1, 1, 1, 1,
 'all', '["logs_auth","logs_sessions","logs_audit_guest"]',
 'Interactive point map of login and session locations resolved from IP GeoIP cache',
 CONCAT(
     '{"source_module":"logs_auth","geo_source":"ip_geo_cache","limit":250,"initial_zoom":4,',
     '"column_filters":{"status":"1"}}'
 ), 1, 1),
(56, 'stats_sessions_timeline_chart', 'User Sessions Over Time (Active vs Ended)', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 6, 4, 4, 12, 3, 10, 1, 1, 1, 1,
 'all', '["logs_sessions"]',
 'Daily timeline of user sessions grouped by current status and termination reason',
 CONCAT(
     '{"source_module":"logs_sessions","chart_type":"area","group_by_field":"created_at","date_interval":"day",',
     '"comparison_mode":"sub_group","split_by_field":"end_reason","date_range":"30d","date_field":"created_at"}'
 ), 1, 1),
(57, 'stats_guest_utm_campaigns_chart', 'Guest Campaigns & UTM Sources', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 6, 4, 4, 12, 3, 10, 1, 1, 1, 1,
 'all', '["logs_audit_guest"]',
 'Top UTM marketing sources and campaign tags recorded on public guest visits',
 CONCAT(
     '{"source_module":"logs_audit_guest","chart_type":"horizontal_bar","group_by_field":"utm_source",',
     '"date_range":"30d","date_field":"created_at","column_filters":{"is_bot":"0","utm_source":"@not_null"}}'
 ), 1, 1),
(58, 'stats_api_status_codes_chart', 'REST API Traffic by HTTP Status', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 6, 4, 4, 12, 3, 10, 1, 1, 1, 1,
 'panel', '["logs_api"]',
 'Distribution of REST and HTMX API requests grouped by HTTP response status code',
 CONCAT(
     '{"source_module":"logs_api","chart_type":"doughnut","group_by_field":"status_code",',
     '"date_range":"30d","date_field":"created_at"}'
 ), 1, 1),
(59, 'stats_audit_operations_chart', 'Audit Operations by Module', 'chart',
 'App\\Core\\Grid\\Widget\\ChartWidgetRenderer', 6, 4, 4, 12, 3, 10, 1, 1, 1, 1,
 'panel', '["logs_audit_actions","logs_audit_create","logs_audit_update","logs_audit_delete"]',
 'Executed domain actions, exports, and audit operations grouped by module',
 CONCAT(
     '{"source_module":"logs_audit_actions","chart_type":"horizontal_bar","group_by_field":"module_name",',
     '"date_range":"30d","date_field":"created_at"}'
 ), 1, 1)
ON DUPLICATE KEY UPDATE
  `label` = VALUES(`label`),
  `category` = VALUES(`category`),
  `handler_class` = VALUES(`handler_class`),
  `default_w` = VALUES(`default_w`),
  `default_h` = VALUES(`default_h`),
  `target_tier` = VALUES(`target_tier`),
  `allowed_modules` = VALUES(`allowed_modules`),
  `description` = VALUES(`description`),
  `default_params` = VALUES(`default_params`);

INSERT INTO `c_core_widget_records`
(`id`, `name`, `label`, `category`, `handler_class`, `default_w`, `default_h`,
 `min_w`, `max_w`, `min_h`, `max_h`, `is_resizable`, `is_movable`, `is_active`, `is_system`,
 `target_tier`, `allowed_modules`, `description`, `default_params`, `created_by`, `owner`)
SELECT `id`, `name`, `label`, `category`, `handler_class`, `default_w`, `default_h`,
       `min_w`, `max_w`, `min_h`, `max_h`, `is_resizable`, `is_movable`, `is_active`, `is_system`,
       `target_tier`, `allowed_modules`, `description`, `default_params`, `created_by`, `owner`
FROM `p_core_widget_records`
WHERE `target_tier` IN ('all', 'crm')
ON DUPLICATE KEY UPDATE
  `label` = VALUES(`label`),
  `category` = VALUES(`category`),
  `handler_class` = VALUES(`handler_class`),
  `default_w` = VALUES(`default_w`),
  `default_h` = VALUES(`default_h`),
  `target_tier` = VALUES(`target_tier`),
  `allowed_modules` = VALUES(`allowed_modules`),
  `description` = VALUES(`description`),
  `default_params` = VALUES(`default_params`);

INSERT INTO `h_core_widget_records`
(`id`, `name`, `label`, `category`, `handler_class`, `default_w`, `default_h`,
 `min_w`, `max_w`, `min_h`, `max_h`, `is_resizable`, `is_movable`, `is_active`, `is_system`,
 `target_tier`, `allowed_modules`, `description`, `default_params`, `created_by`, `owner`)
SELECT `id`, `name`, `label`, `category`, `handler_class`, `default_w`, `default_h`,
       `min_w`, `max_w`, `min_h`, `max_h`, `is_resizable`, `is_movable`, `is_active`, `is_system`,
       `target_tier`, `allowed_modules`, `description`, `default_params`, `created_by`, `owner`
FROM `p_core_widget_records`
WHERE `target_tier` IN ('all', 'helpdesk')
ON DUPLICATE KEY UPDATE
  `label` = VALUES(`label`),
  `category` = VALUES(`category`),
  `handler_class` = VALUES(`handler_class`),
  `default_w` = VALUES(`default_w`),
  `default_h` = VALUES(`default_h`),
  `target_tier` = VALUES(`target_tier`),
  `allowed_modules` = VALUES(`allowed_modules`),
  `description` = VALUES(`description`),
  `default_params` = VALUES(`default_params`);

INSERT INTO `s_core_widget_records`
(`id`, `name`, `label`, `category`, `handler_class`, `default_w`, `default_h`,
 `min_w`, `max_w`, `min_h`, `max_h`, `is_resizable`, `is_movable`, `is_active`, `is_system`,
 `target_tier`, `allowed_modules`, `description`, `default_params`, `created_by`, `owner`)
SELECT `id`, `name`, `label`, `category`, `handler_class`, `default_w`, `default_h`,
       `min_w`, `max_w`, `min_h`, `max_h`, `is_resizable`, `is_movable`, `is_active`, `is_system`,
       `target_tier`, `allowed_modules`, `description`, `default_params`, `created_by`, `owner`
FROM `p_core_widget_records`
WHERE `target_tier` IN ('all', 'shop')
ON DUPLICATE KEY UPDATE
  `label` = VALUES(`label`),
  `category` = VALUES(`category`),
  `handler_class` = VALUES(`handler_class`),
  `default_w` = VALUES(`default_w`),
  `default_h` = VALUES(`default_h`),
  `target_tier` = VALUES(`target_tier`),
  `allowed_modules` = VALUES(`allowed_modules`),
  `description` = VALUES(`description`),
  `default_params` = VALUES(`default_params`);
