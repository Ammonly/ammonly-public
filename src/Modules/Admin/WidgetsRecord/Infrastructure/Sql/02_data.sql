-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- System Core Baseline Data: Record Widgets Catalog (p_core_record_widget_records)
-- ============================================================================

INSERT INTO `p_core_record_widget_records`
(`id`, `name`, `label`, `category`, `widget_type`, `handler_class`, `is_global`,
 `supported_modules`, `default_w`, `default_h`, `min_w`, `max_w`, `min_h`, `max_h`,
 `is_resizable`, `is_movable`, `is_active`, `is_system`, `description`, `default_params`,
 `created_by`, `owner`)
VALUES
(1, 'record_fields_summary', 'Default Record Summary', 'overview', 'fields_card',
 'App\\Core\\RecordWidget\\Renderer\\FieldsSummaryWidgetRenderer', 1, NULL, 4, 14, 3, 12, 4, 24, 1, 1, 1, 1,
 'Summary card of key fields, header, and status of a single record',
 '{"show_header":true,"show_status":true}', 1, 1),
(2, 'record_timeline', 'Activity Timeline', 'activity', 'timeline',
 'App\\Core\\RecordWidget\\Renderer\\TimelineWidgetRenderer', 1, NULL, 5, 12, 3, 12, 4, 20, 1, 1, 1, 1,
 'Interactive timeline linked to the record (emails, notes, calls, tickets)',
 '{"allow_add_note":true,"filters":["all","emails","tickets","notes","calls"]}', 1, 1),
(3, 'record_kpi_metrics', 'KPI Metrics & Finance', 'analytics', 'kpi_metric',
 'App\\Core\\RecordWidget\\Renderer\\KpiMetricsWidgetRenderer', 0, '["companies","contracts","tickets"]',
 5, 3, 3, 12, 2, 8, 1, 1, 1, 1,
 'Key performance indicators, revenue statistics, open opportunities, and SLA deadlines',
 '{"metrics":["revenue_12m","open_opportunities","open_tickets","last_contact"]}', 1, 1),
(4, 'record_relation_table', 'Default Record Tabs', 'relations', 'relation_list',
 'App\\Core\\RecordWidget\\Renderer\\RelationTableWidgetRenderer', 1, NULL, 8, 14, 3, 12, 3, 24, 1, 1, 1, 1,
 'Default container of tabs, 1:M, and M:M relations linked to the current record',
 '{"target_relation":"contacts","limit":5}', 1, 1),
(5, 'record_chart', 'Record Analytical Chart', 'analytics', 'chart',
 'App\\Core\\RecordWidget\\Renderer\\RecordChartWidgetRenderer', 0, '["companies","contracts"]',
 5, 4, 3, 12, 3, 10, 1, 1, 1, 1,
 'Interactive trend chart (monthly sales, ticket volume, progress)',
 '{"chart_type":"bar","period":"12m"}', 1, 1),
(6, 'record_quick_actions', 'Record Quick Actions', 'overview', 'quick_actions',
 'App\\Core\\RecordWidget\\Renderer\\QuickActionsWidgetRenderer', 1, NULL, 4, 2, 2, 12, 2, 6, 1, 1, 1, 1,
 'Business quick action buttons: send email, call, create ticket',
 '{"actions":["send_email","call","add_ticket","add_opportunity"]}', 1, 1),
(7, 'record_translations', 'Translations', 'overview', 'translations',
 'App\\Core\\RecordWidget\\Renderer\\TranslationsWidgetRenderer', 0, '["system_languages"]',
 12, 12, 4, 12, 4, 20, 1, 1, 1, 1,
 'Translation editor and viewer linked to the language pack',
 '{"hide_tab_headers":true}', 1, 1),
(8, 'record_cron_activity', 'CRON Activity Chart', 'analytics', 'chart',
 'App\\Core\\RecordWidget\\Renderer\\CronActivityWidgetRenderer', 0, '["automation_cron","cron"]',
 8, 12, 4, 12, 4, 16, 1, 1, 1, 1,
 'Execution history and activity chart for CRON jobs (24h/7d/30d)',
 '{"chart_type":"bar","date_range":"24h"}', 1, 1),
(9, 'record_checklist', 'Process Checklist', 'overview', 'checklist',
 'App\\Modules\\Automation\\Checklist\\Presentation\\Widget\\ChecklistRecordWidgetRenderer', 1, NULL,
 3, 12, 3, 12, 4, 24, 1, 1, 1, 1,
 'Stage-driven checklist widget with progress tracking, hints, and task dependencies',
 '{"auto_expand_current_stage":true}', 1, 1),
(10, 'record_kanban', 'Embedded Kanban Board', 'relations', 'kanban',
 'App\\Core\\RecordWidget\\Renderer\\KanbanRecordWidgetRenderer', 1, NULL,
 8, 12, 4, 12, 6, 24, 1, 1, 1, 1,
 'Embedded Kanban board scoped to related stage-enabled records of the current entity',
 '{"target_module":"project_tasks"}', 1, 1),
(11, 'record_calendar', 'Embedded Calendar Agenda', 'activity', 'calendar',
 'App\\Core\\RecordWidget\\Renderer\\CalendarRecordWidgetRenderer', 1, NULL,
 8, 12, 4, 12, 6, 24, 1, 1, 1, 1,
 'Embedded monthly and agenda calendar scoped to activities linked to the current record',
 '{"target_module":"calendar"}', 1, 1)
ON DUPLICATE KEY UPDATE
  `label` = VALUES(`label`),
  `category` = VALUES(`category`),
  `widget_type` = VALUES(`widget_type`),
  `handler_class` = VALUES(`handler_class`),
  `default_w` = VALUES(`default_w`),
  `default_h` = VALUES(`default_h`),
  `description` = VALUES(`description`),
  `default_params` = VALUES(`default_params`);

-- ============================================================================
-- Module Record Widget Placements (p_core_relation_record_widget_records)
-- Module 17 (system_languages): fields summary & tabs hidden, translations 12-col
-- Module 7 (automation_cron): tabs hidden by default, cron activity chart 8-col
-- ============================================================================
INSERT INTO `p_core_relation_record_widget_records`
(`id`, `name`, `label`, `module_id`, `widget_id`, `pos_x`, `pos_y`, `width`, `height`,
 `is_locked`, `widget_params`, `user_id`, `is_active`, `sort_order`, `special_access`,
 `created_by`, `owner`)
VALUES
(1, 'rel_lang_summary', 'Default Record Summary', 17, 1, 0, 0, 4, 12, 0, NULL, NULL, 0, 10, 1, 1, 1),
(2, 'rel_lang_relations', 'Default Record Tabs', 17, 4, 4, 0, 8, 12, 0, NULL, NULL, 0, 20, 1, 1, 1),
(3, 'rel_lang_translations', 'Translations', 17, 7, 0, 0, 12, 12, 0,
 '{"hide_tab_headers":true}', NULL, 1, 30, 1, 1, 1),
(4, 'rel_cron_summary', 'Default Record Summary', 7, 1, 0, 0, 4, 12, 0, NULL, NULL, 1, 10, 1, 1, 1),
(5, 'rel_cron_activity', 'CRON Activity', 7, 8, 4, 0, 8, 12, 0,
 '{"date_range":"24h","chart_type":"bar"}', NULL, 1, 20, 1, 1, 1),
(6, 'rel_cron_relations', 'Tabs & Relations', 7, 4, 4, 12, 8, 12, 0, NULL, NULL, 0, 30, 1, 1, 1)
ON DUPLICATE KEY UPDATE
  `label` = VALUES(`label`),
  `pos_x` = VALUES(`pos_x`),
  `pos_y` = VALUES(`pos_y`),
  `width` = VALUES(`width`),
  `height` = VALUES(`height`),
  `is_active` = VALUES(`is_active`),
  `widget_params` = VALUES(`widget_params`);
