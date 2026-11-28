-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Menu - Filter Definitions (Module 2: system_menu)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`,`name`,`label`,`icon_class`,`visible_fields`,`default_sort`,`default_order`,
 `per_page`,`is_default`,`is_system`,`scope`,`conditions`,`co_owners`,`created_by`,`owner`)
VALUES
(2, 'all', 'All', 'bi bi-list-nested',
 '["label","target_tier_id","route_url","icon_class","sort_order","is_active","special_access"]',
 'sort_order','ASC',25,1,1,'public',NULL,NULL,1,1),
(2, 'panel', 'Panel', 'bi bi-hdd-rack',
 '["label","target_tier_id","route_url","icon_class","sort_order","is_active","special_access"]',
 'sort_order','ASC',25,0,1,'public',
 '[{"field":"target_tier_id","operator":"=","value":1}]',NULL,1,1),
(2, 'helpdesk', 'Helpdesk', 'bi bi-headset',
 '["label","target_tier_id","route_url","icon_class","sort_order","is_active","special_access"]',
 'sort_order','ASC',25,0,1,'public',
 '[{"field":"target_tier_id","operator":"=","value":2}]',NULL,1,1),
(2, 'crm', 'CRM', 'bi bi-person-workspace',
 '["label","target_tier_id","route_url","icon_class","sort_order","is_active","special_access"]',
 'sort_order','ASC',25,0,1,'public',
 '[{"field":"target_tier_id","operator":"=","value":3}]',NULL,1,1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `is_default` = VALUES(`is_default`),
    `conditions` = VALUES(`conditions`);
