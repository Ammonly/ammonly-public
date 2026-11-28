-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Security - Filter Definitions (Module 55: user_password_resets)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`,`name`,`label`,`icon_class`,`visible_fields`,`default_sort`,`default_order`,
 `per_page`,`is_default`,`is_system`,`scope`,`conditions`,`co_owners`,`created_by`,`owner`)
VALUES
(55,'all','All', 'bi bi-key',
 '["actor_tier_id","user_type","user_id","expires_at","used_at","ip_address","created_at","special_access"]',
 'created_at','DESC',15,1,1,'public',NULL,NULL,1,1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`);
