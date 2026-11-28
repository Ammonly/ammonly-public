-- For full copyright and license information, please see the LICENSE.md file.

-- file that was distributed with this source code.

-- ============================================================================
-- Required Baseline Data: Default Filters for User Profile (c_core_filter_records)
-- ============================================================================
INSERT INTO `c_core_filter_records`
(`module_id`,`name`,`label`,`icon_class`,`visible_fields`,`default_sort`,`default_order`,
 `per_page`,`is_default`,`is_system`,`scope`,`conditions`,`co_owners`,`created_by`,`owner`)
VALUES
(1, 'all','All', 'bi bi-boxes',
 '["label","name","type","tier","is_panel_managed","route_url","version","special_access"]',
 'label','ASC',15,1,1,'public',NULL,NULL,1,1),
(2, 'all','All', 'bi bi-list-nested',
 '["label","route_url","icon_class","sort_order","special_access"]',
 'sort_order','ASC',15,1,1,'public',NULL,NULL,1,1),
(3, 'all','All', 'bi bi-ui-checks',
 '["label","name","category","db_type","special_access"]',
 'label','ASC',15,1,1,'public',NULL,NULL,1,1),
(10,'all','All', 'bi bi-input-cursor-text',
 '["field_key","label","module_id","uitype_id","is_mandatory","is_sortable","special_access"]',
 'module_id','ASC',15,1,1,'public',NULL,NULL,1,1),
(11,'all','All', 'bi bi-funnel',
 '["label","name","module_id","scope","is_default","is_system","special_access"]',
 'module_id','ASC',15,1,1,'public',NULL,NULL,1,1),
(17,'all','All', 'bi bi-translate',
 '["name","code","native_name","is_default","special_access"]',
 'name','ASC',15,1,1,'public',NULL,NULL,1,1),
(19,'all','All', 'bi bi-menu-button-wide',
 '["name","module_id","label","special_access"]',
 'name','ASC',15,1,1,'public',NULL,NULL,1,1),
(25,'all','All', 'bi bi-tags',
 '["name","module_id","label","special_access"]',
 'name','ASC',15,1,1,'public',NULL,NULL,1,1),
(28,'all','All', 'bi bi-layout-wtf',
 '["label","name","module_id","icon_class","is_default","special_access"]',
 'sort_order','ASC',15,1,1,'public',NULL,NULL,1,1),
(29,'all','All', 'bi bi-grid-3x3-gap',
 '["label","name","category","default_w","default_h","special_access"]',
 'label','ASC',15,1,1,'public',NULL,NULL,1,1),
(34,'all','All', 'bi bi-123',
 '["label","prefix","module_id","current_number","special_access"]',
 'label','ASC',15,1,1,'public',NULL,NULL,1,1),
(37,'all','All', 'bi bi-layout-split',
 '["label","name","module_id","sort_order","special_access"]',
 'sort_order','ASC',15,1,1,'public',NULL,NULL,1,1),
(24,'all','All', 'bi bi-diagram-2',
 '["label","name","source_module_id","target_module_id","relation_type","special_access"]',
 'sort_order','ASC',15,1,1,'public',NULL,NULL,1,1),
(27,'all','All', 'bi bi-diagram-3',
 '["label","name","source_module_ids","target_module_ids","relation_type","special_access"]',
 'label','ASC',15,1,1,'public',NULL,NULL,1,1),
(30,'all','All', 'bi bi-grid-1x2-fill',
 '["label","name","module_id","widget_id","sort_order","special_access"]',
 'sort_order','ASC',15,1,1,'public',NULL,NULL,1,1),
(52,'all','All', 'bi bi-lightning-charge',
 '["label","name","category","target_type","handler_key","special_access"]',
 'sort_order','ASC',15,1,1,'public',NULL,NULL,1,1),
(7, 'all','All', 'bi bi-stopwatch',
 '["name","label","expression","is_active","is_running","last_run_at","next_run_at","special_access"]',
 'name','ASC',15,1,1,'public',NULL,NULL,1,1),
(20,'all','All', 'bi bi-arrow-repeat',
 '["label","job_type","status","progress_percent","processed_items","total_items","created_at","special_access"]',
 'id','DESC',15,1,1,'public',NULL,NULL,1,1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`);

