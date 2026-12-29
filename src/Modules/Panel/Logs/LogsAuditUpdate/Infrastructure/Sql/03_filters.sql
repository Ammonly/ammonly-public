-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_filter_records`
(`module_id`,`name`,`label`,`icon_class`,`visible_fields`,`default_sort`,`default_order`,
 `per_page`,`is_default`,`is_system`,`scope`,`conditions`,`created_by`,`owner`)
VALUES
(14,'all','All', 'bi bi-journal-text',
 '["field_key","module_name","record_id","old_value","new_value","actor_id","created_at","special_access"]',
 'id','DESC',15,1,1,'public',NULL,1,1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`),
 `icon_class` = VALUES(`icon_class`),
`visible_fields` = VALUES(`visible_fields`);
