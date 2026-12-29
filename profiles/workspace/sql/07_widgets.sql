-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Universal Dashboard Widgets Catalog (CRM Tier 3)
-- ============================================================================

INSERT INTO `t2_core_widget_records`
(`id`, `name`, `label`, `category`, `handler_class`, `default_w`, `default_h`,
 `min_w`, `max_w`, `min_h`, `max_h`, `is_resizable`, `is_movable`, `is_active`, `is_system`,
 `target_tier`, `allowed_modules`, `description`, `default_params`, `created_by`, `owner`)
VALUES
(1, 'current_calendar_events', 'Current events', 'list',
 'App\\Modules\\Workspace\\Desk\\Calendar\\Infrastructure\\Widget\\CurrentEventsWidgetRenderer', 6, 5, 4, 12, 3, 10, 1,
 1, 1, 1,
 'all', '["calendar"]', 'Scheduled and ongoing meetings and tasks in the calendar',
 '{"icon":"bi bi-calendar-check","badge_class":"bg-primary text-white","default_active":true}', 1, 1),
(2, 'overdue_calendar_events', 'Overdue events', 'list',
 'App\\Modules\\Workspace\\Desk\\Calendar\\Infrastructure\\Widget\\OverdueEventsWidgetRenderer', 6, 5, 4, 12, 3, 10, 1,
 1, 1, 1,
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
(22, 'process_rhythm_assistant', 'Process Rhythm Assistant', 'kpi',
 'App\\Core\\Grid\\Widget\\ProcessRhythmWidgetRenderer', 6, 5, 4, 12, 3, 10, 1, 1, 1, 1,
 'all', NULL, 'Actionable process hygiene assistant surfacing overdue stage SLAs and missing follow-ups',
 '{"limit":6}', 1, 1),
(23, 'process_analytics_chart', 'Process Analytics & Forecast', 'chart',
 'App\\Core\\Grid\\Widget\\ProcessAnalyticsWidgetRenderer', 6, 5, 4, 12, 4, 12, 1, 1, 1, 1,
 'all', NULL, 'Weighted pipeline forecast, quota attainment, funnel velocity, and transition reason analytics',
 '{"module":"opportunities","mode":"weighted_forecast"}', 1, 1)
ON DUPLICATE KEY UPDATE
  `label` = VALUES(`label`),
  `category` = VALUES(`category`),
  `target_tier` = VALUES(`target_tier`),
  `allowed_modules` = VALUES(`allowed_modules`),
  `description` = VALUES(`description`),
  `default_params` = VALUES(`default_params`);
