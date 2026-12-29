-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_filter_records`
(`module_id`,`name`,`label`,`icon_class`,`visible_fields`,`default_sort`,`default_order`,
 `per_page`,`is_default`,`is_system`,`scope`,`conditions`,`created_by`,`owner`)
VALUES
(13,'all','All', 'bi bi-box-arrow-in-right',
 '["module_name","record_id","actor_id","ip_address","created_at","special_access"]',
 'id','DESC',15,1,1,'public',NULL,1,1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`),
 `icon_class` = VALUES(`icon_class`),
`visible_fields` = VALUES(`visible_fields`);
