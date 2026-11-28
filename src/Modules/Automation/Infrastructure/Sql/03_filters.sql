-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Automation - Filters (Modules: 7 CRON, 20 Queue, 65 Workflows)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`,`name`,`label`,`icon_class`,`visible_fields`,`default_sort`,`default_order`,
 `per_page`,`is_default`,`is_system`,`scope`,`conditions`,`co_owners`,`created_by`,`owner`)
VALUES
(7, 'all','All', 'bi bi-stopwatch',
 '["name","label","expression","is_active","is_running","last_run_at","next_run_at","special_access"]',
 'name','ASC',15,1,1,'public',NULL,NULL,1,1),
(20,'all','All', 'bi bi-arrow-repeat',
 '["label","job_type","status","progress_percent","processed_items","total_items","created_at","special_access"]',
 'id','DESC',15,1,1,'public',NULL,NULL,1,1),
(65,'all','All', 'bi bi-diagram-3-fill',
 '["name","target_module","trigger_type","execution_frequency","is_active","total_runs","last_run_at"]',
 'name','ASC',15,1,1,'public',NULL,NULL,1,1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`);
