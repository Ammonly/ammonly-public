-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Calendar - Default & GTD Cadence Filters (Module 84)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `created_by`, `owner`)
VALUES
(84, 'all', 'All Events', 'bi bi-calendar3',
 CONCAT('["subject","organizations","start_date","end_date","event_type",',
   '"status","owner","special_access"]'),
 'start_date', 'ASC', 25, 1, 1, 'public', NULL, 1, 1),
(84, 'my_events', 'My Events', 'bi bi-person-check',
 CONCAT('["subject","organizations","start_date","end_date",',
   '"event_type","status","location","special_access"]'),
 'start_date', 'ASC', 25, 0, 1, 'public',
 '[{"field":"owner","operator":"equals_current_user","value":""}]', 1, 1),
(84, 'overdue', 'Overdue', 'bi bi-exclamation-octagon',
 CONCAT('["subject","organizations","process_ref","start_date","event_type",',
   '"status","owner","special_access"]'),
 'start_date', 'ASC', 25, 0, 1, 'public',
 CONCAT('[{"field":"start_date","operator":"date_overdue","value":""},',
   '{"field":"status","operator":"not_in","value":["completed","cancelled"]}]'), 1, 1),
(84, 'today', 'Today', 'bi bi-sun',
 CONCAT('["subject","organizations","process_ref","start_date","end_date",',
   '"event_type","status","owner","special_access"]'),
 'start_date', 'ASC', 25, 0, 1, 'public',
 '[{"field":"start_date","operator":"date_today","value":""}]', 1, 1),
(84, 'tomorrow', 'Tomorrow', 'bi bi-sunrise',
 CONCAT('["subject","organizations","process_ref","start_date","end_date",',
   '"event_type","status","owner","special_access"]'),
 'start_date', 'ASC', 25, 0, 1, 'public',
 '[{"field":"start_date","operator":"date_tomorrow","value":""}]', 1, 1),
(84, 'this_week', 'This Week', 'bi bi-calendar-week',
 CONCAT('["subject","organizations","process_ref","start_date","end_date",',
   '"event_type","status","owner","special_access"]'),
 'start_date', 'ASC', 25, 0, 1, 'public',
 '[{"field":"start_date","operator":"date_this_week","value":""}]', 1, 1),
(84, 'unscheduled', 'No Due Date', 'bi bi-calendar-minus',
 CONCAT('["subject","organizations","process_ref","event_type","status",',
   '"owner","special_access"]'),
 'id', 'DESC', 25, 0, 1, 'public',
 '[{"field":"start_date","operator":"is_empty","value":""}]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `conditions` = VALUES(`conditions`);
