-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/About - Filter Definitions (Modules: 9 Licenses, 32 Requirements)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`,`name`,`label`,`icon_class`,`visible_fields`,`default_sort`,`default_order`,
 `per_page`,`is_default`,`is_system`,`scope`,`conditions`,`co_owners`,`created_by`,`owner`)
VALUES
(9, 'all','All', 'bi bi-info-square',
 '["name","version","license","type","description","special_access"]',
 'name','ASC',15,1,1,'public',NULL,NULL,1,1),
(32,'all','All', 'bi bi-heart-pulse',
 '["parameter","category","required_value","current_value","status","recommendation","special_access"]',
 'parameter','ASC',15,1,1,'public',NULL,NULL,1,1),
(33,'all','All', 'bi bi-shield-check',
 '["check_name","category","status","severity","description","recommendation","special_access"]',
 'check_name','ASC',15,1,1,'public',NULL,NULL,1,1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`);
