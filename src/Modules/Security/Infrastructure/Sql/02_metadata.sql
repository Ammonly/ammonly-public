-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Security - Field Definitions for Module 55 (user_password_resets)
-- ============================================================================

INSERT INTO `p_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `created_by`, `owner`)
VALUES
(55,'id',          'upr.id',          'ID',                     2001,1,1,0,0,1,1,10,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(55,'actor_tier_id','upr.actor_tier_id','Tier',                7001,1,1,1,0,1,1,15,
 NULL,'tiers','p_core_tiers','id','name',NULL,NULL,NULL,'1',NULL,1,1),
(55,'user_type',   'upr.user_type',   'Type',        1001,1,1,1,0,1,1,18,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,'administrator',NULL,1,1),
(55,'user_id',     'upr.user_id',     'User',                   7004,1,1,1,0,0,1,20,
 NULL,'system_users','p_mod_users_records','id','username',NULL,NULL,NULL,NULL,NULL,1,1),
(55,'token_hash',  'upr.token_hash',  'Token Hash (SHA-256)',   1001,1,1,1,1,0,1,30,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(55,'expires_at',  'upr.expires_at',  'Expiry Date',             4002,1,1,1,0,0,1,40,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(55,'used_at',     'upr.used_at',     'Used At',     4002,1,1,0,0,0,1,50,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(55,'ip_address',  'upr.ip_address',  'IP Address',               1004,1,1,1,0,0,1,60,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(55,'user_agent',  'upr.user_agent',  'User-Agent',             1001,0,1,1,0,0,1,70,
 NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(55, 'special_access', 'upr.special_access','Access',   6001,1,1,0,0,1,1,80,
 80,NULL,NULL,NULL,NULL,NULL,NULL,NULL,'1',NULL,1,1),
(55,'created_by',  'upr.created_by',  'Created By',             7004,1,1,0,0,1,1,90,
 NULL,'system_users','p_mod_users_records','id','username',NULL,
 '{"is_visible_create":false,"is_visible_edit":false}',NULL,NULL,NULL,1,1),
(55,'owner',       'upr.owner',       'Owner',                  7004,1,1,0,0,0,0,100,
 NULL,'system_users','p_mod_users_records','id','username',NULL,
 '{"is_visible_create":false,"is_visible_edit":false}',NULL,NULL,NULL,1,1),
(55,'co_owners',   'upr.co_owners',   'Co-owners',              7005,0,1,0,0,0,0,110,
 NULL,'system_users','p_mod_users_records','id','username',NULL,
 '{"is_visible_create":false,"is_visible_edit":false}',NULL,NULL,NULL,1,1),
(55,'created_at',  'upr.created_at',  'Created At',             4002,1,1,0,0,1,1,120,
 NULL,NULL,NULL,NULL,NULL,NULL,'{"is_visible_create":false,"is_visible_edit":false}',NULL,NULL,NULL,1,1),
(55,'updated_at',  'upr.updated_at',  'Updated At',             4002,1,1,1,0,1,1,130,
 NULL,NULL,NULL,NULL,NULL,NULL,'{"is_visible_create":false,"is_visible_edit":false}',NULL,NULL,NULL,1,1)
ON DUPLICATE KEY UPDATE
    label = VALUES(label),
    uitype_id = VALUES(uitype_id),
    is_sortable = VALUES(is_sortable),
    is_filterable = VALUES(is_filterable);


-- ============================================================================
-- Section & Field Definitions for Module 230 (system_access)
-- ============================================================================

INSERT INTO `p_core_section_records`
(`module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(230, 'basic', 'Basic Information', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `sort_order` = VALUES(`sort_order`);

INSERT INTO `p_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `created_by`, `owner`)
VALUES
(230, 'id', 'acc.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 900,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(230, 'name', 'acc.name', 'Name', 1001, 1, 1, 1, 1, 0, 0, 10,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Access profile name...', 1, 1),
(230, 'code', 'acc.code', 'System Key', 1001, 1, 1, 0, 1, 0, 0, 20,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(230, 'status', 'acc.status', 'Status', 6001, 1, 1, 1, 0, 0, 0, 30,
 161, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'active', NULL, 1, 1),
(230, 'is_default', 'acc.is_default', 'Default', 5001, 1, 1, 0, 0, 0, 0, 32,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1),
(230, 'description', 'acc.description', 'Description', 1002, 0, 0, 0, 0, 0, 0, 1000,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(230, 'special_access', 'acc.special_access', 'Access', 6001, 1, 1, 0, 0, 1, 1, 960,
 80, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1),
(230, 'created_at', 'acc.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 940,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(230, 'updated_at', 'acc.updated_at', 'Updated At', 4002, 1, 1, 0, 0, 1, 1, 950,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(230, 'created_by', 'acc.created_by', 'Created By', 7004, 1, 1, 0, 0, 1, 1, 930,
 NULL, 'users', 'p_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1),
(230, 'owner', 'acc.owner', 'Owner', 7004, 1, 1, 0, 0, 0, 0, 910,
 NULL, 'users', 'p_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1),
(230, 'co_owners', 'acc.co_owners', 'Co-owners', 7005, 0, 1, 0, 0, 0, 0, 920,
 NULL, 'users', 'p_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `sort_order` = VALUES(`sort_order`);

UPDATE `p_core_field_records` f
JOIN `p_core_section_records` s ON s.module_id = f.module_id AND s.name = 'basic'
SET f.section_id = s.id
WHERE f.module_id = 230;

INSERT INTO `p_core_filter_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `special_access`, `created_by`, `owner`)
VALUES
(239, 230, 'all', 'All Access Rules', 'bi bi-shield-lock-fill',
 '["name","code","description","status"]', 'name', 'ASC',
 20, 1, 1, 'public', 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `visible_fields` = VALUES(`visible_fields`);

-- ============================================================================
-- Add access_id, structure_id, and parent_id fields for Module 16 (system_users)
-- ============================================================================

INSERT INTO `p_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `created_by`, `owner`)
VALUES
(16, 'access_id', 'usr.access_id', 'Access Scope', 7001,
 1, 1, 0, 0, 0,
 0, 146, NULL, 'system_access', 'p_mod_access_records',
 'id', 'name', NULL, NULL,
 NULL, '1', 'Select access level...', 1, 1),
(16, 'structure_id', 'usr.structure_id', 'Structure', 7001,
 1, 1, 0, 0, 0,
 0, 147, NULL, 'system_structure', 'p_mod_structure_records',
 'id', 'name', NULL, NULL,
 NULL, NULL, 'Select structure...', 1, 1),
(16, 'parent_id', 'usr.parent_id', 'Supervisor', 7004,
 1, 1, 0, 0, 0,
 0, 148, NULL, 'system_users', 'p_mod_users_records',
 'id', 'username', NULL, NULL,
 NULL, NULL, 'Select supervisor...', 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`);

UPDATE `p_core_field_records` f
JOIN `p_core_section_records` s ON s.module_id = f.module_id AND s.name = 'basic'
SET f.section_id = s.id
WHERE f.module_id = 16 AND f.field_key IN ('access_id', 'structure_id', 'parent_id');
