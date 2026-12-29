-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_filter_records`
(`module_id`,`name`,`label`,`icon_class`,`visible_fields`,`default_sort`,`default_order`,
 `per_page`,`is_default`,`is_system`,`scope`,`conditions`,`created_by`,`owner`)
VALUES
(119,'all','All', 'bi bi-lightning-charge',
 '["module_name","action_name","file_type","filename","is_downloaded","download_count","actor_id","created_at"]',
 'id','DESC',15,1,1,'public',NULL,1,1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`),
 `icon_class` = VALUES(`icon_class`),
`visible_fields` = VALUES(`visible_fields`);
