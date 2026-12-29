-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: SystemApi (#295 system_api) - Metadata, Picklists & Fields
-- ============================================================================

INSERT INTO `t1_core_module_records`
(`id`, `type`, `name`, `tier_id`, `tier`, `system_key`, `is_panel_managed`, `label`, `route_url`, `api_endpoint`,
 `icon_class`, `version`, `is_active`, `has_list`, `has_grid`, `has_tree`, `default_view`, `description`,
 `table_name`, `table_alias`, `primary_key`, `allowed_hosts`, `created_by`, `owner`)
VALUES
(295, 'crud', 'system_api', 1, 'panel', 'panel.system_api', 1, 'API Accounts', '/system/api',
 '/api/v1/panel/system/engine/system_api', 'bi bi-key-fill', '1.0.0', 1, 1, 0, 1, 'tree',
 'Multi-tier API accounts, user/profile/access bindings, and compiled endpoint inspector',
 't1_core_api_key_records', 'apik', 'id', '[1]', 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`),
 `route_url` = VALUES(`route_url`),
 `api_endpoint` = VALUES(`api_endpoint`),
 `icon_class` = VALUES(`icon_class`),
 `has_tree` = VALUES(`has_tree`),
 `default_view` = VALUES(`default_view`),
 `is_panel_managed` = VALUES(`is_panel_managed`),
 `table_name` = VALUES(`table_name`),
 `table_alias` = VALUES(`table_alias`);

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(895, 295, 'api_plane', 'API Plane', 'Three-plane API isolation level (System, User, Guest)', 1, 1, 1, 1),
(896, 295, 'api_ownership_mode', 'API Ownership Mode', 'Record ownership isolation mode for API actor', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`),
 `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `is_default`, `is_active`,
 `created_by`, `owner`)
VALUES
(89501, 895, 'system', 'System (Privileged)', 10, 'danger', 'bi bi-shield-lock-fill', 0, 1, 1, 1),
(89502, 895, 'user', 'User (Authenticated)', 20, 'primary', 'bi bi-person-check', 1, 1, 1, 1),
(89503, 895, 'guest', 'Guest (Restricted Public)', 30, 'secondary', 'bi bi-globe', 0, 1, 1, 1),
(89601, 896, 'user', 'Bound User Ownership', 10, 'primary', 'bi bi-person-badge', 1, 1, 1, 1),
(89602, 896, 'ephemeral_token', 'Ephemeral Session / Record Token', 20, 'warning', 'bi bi-key', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`),
 `color` = VALUES(`color`),
 `sort_order` = VALUES(`sort_order`);

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(29501, 295, 'identity', 'Identity, Plane & Permissions Binding', 'bi bi-person-lock', 10, 1, 1, 1, 1, 1),
(29502, 295, 'security', 'Credentials, Network & Rate Quotas', 'bi bi-shield-key', 20, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`),
 `sort_order` = VALUES(`sort_order`);

INSERT INTO `t1_core_field_records`
(`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `default_value`, `created_by`, `owner`)
VALUES
(295, 29501, 'name', 'apik.name', 'Account Name', 1001, 1, 1, 1, 0, 0, 0, 10,
 NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(295, 29501, 'api_plane', 'apik.api_plane', 'API Plane', 6001, 1, 1, 1, 0, 0, 0, 20,
 895, NULL, NULL, NULL, NULL, 'user', 1, 1),
(295, 29501, 'bound_user_id', 'apik.bound_user_id', 'Bound Tier User', 7004, 1, 1, 0, 0, 0, 0, 30,
 NULL, 'users', 't1_mod_users_records', 'id', 'username', NULL, 1, 1),
(295, 29501, 'profile_id', 'apik.profile_id', 'Permission Profile', 7001, 1, 1, 1, 0, 0, 0, 40,
 NULL, 'system_profiles', 't1_mod_profiles_records', 'id', 'name', NULL, 1, 1),
(295, 29501, 'access_id', 'apik.access_id', 'Access Rule', 7001, 1, 1, 1, 0, 0, 0, 50,
 NULL, 'system_access', 't1_mod_access_records', 'id', 'name', NULL, 1, 1),
(295, 29501, 'ownership_mode', 'apik.ownership_mode', 'Ownership Mode', 6001, 1, 1, 1, 0, 0, 0, 60,
 896, NULL, NULL, NULL, NULL, 'user', 1, 1),
(295, 29501, 'description', 'apik.description', 'Description', 1002, 0, 0, 0, 0, 0, 0, 70,
 NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(295, 29502, 'key_prefix', 'apik.key_prefix', 'Key Prefix', 1001, 1, 1, 0, 0, 1, 1, 110,
 NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(295, 29502, 'mtls_fingerprint', 'apik.mtls_fingerprint', 'mTLS Fingerprint', 1001, 0, 1, 0, 0, 0, 0, 120,
 NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(295, 29502, 'allowed_ips_json', 'apik.allowed_ips_json', 'Allowed IP / CIDR List', 1002, 0, 0, 0, 0, 0, 0, 130,
 NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(295, 29502, 'scopes', 'apik.scopes', 'Granted Scopes (JSON)', 1002, 0, 0, 0, 0, 0, 0, 135,
 NULL, NULL, NULL, NULL, NULL, '[]', 1, 1),
(295, 29502, 'rate_limit', 'apik.rate_limit', 'Rate Limit (req/min)', 2001, 1, 1, 1, 0, 0, 0, 140,
 NULL, NULL, NULL, NULL, NULL, '120', 1, 1),
(295, 29502, 'max_records_per_hour', 'apik.max_records_per_hour', 'Max Records / Hour', 2001, 1, 1, 1, 0, 0, 0, 150,
 NULL, NULL, NULL, NULL, NULL, '10000', 1, 1),
(295, 29502, 'expires_at', 'apik.expires_at', 'Expires At', 4002, 1, 1, 0, 0, 0, 0, 160,
 NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(295, 29502, 'last_used_at', 'apik.last_used_at', 'Last Used At', 4002, 1, 1, 0, 0, 1, 1, 170,
 NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(295, 29502, 'is_system_account', 'apik.is_system_account', 'Built-in System Account', 5001, 1, 1, 0, 0, 1, 1, 180,
 NULL, NULL, NULL, NULL, NULL, '0', 1, 1),
(295, 29502, 'id', 'apik.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 900,
 NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(295, 29502, 'owner', 'apik.owner', 'Owner', 7004, 1, 1, 0, 0, 0, 0, 910,
 NULL, 'users', 't1_mod_users_records', 'id', 'username', NULL, 1, 1),
(295, 29502, 'co_owners', 'apik.co_owners', 'Co-owners', 7005, 0, 1, 0, 0, 0, 0, 920,
 NULL, 'users', 't1_mod_users_records', 'id', 'username', NULL, 1, 1),
(295, 29502, 'created_by', 'apik.created_by', 'Created By', 7004, 1, 1, 0, 0, 1, 1, 930,
 NULL, 'users', 't1_mod_users_records', 'id', 'username', NULL, 1, 1),
(295, 29502, 'created_at', 'apik.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 940,
 NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(295, 29502, 'updated_at', 'apik.updated_at', 'Updated At', 4002, 1, 1, 0, 0, 1, 1, 950,
 NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(295, 29502, 'special_access', 'apik.special_access', 'Access', 6010, 1, 1, 0, 0, 1, 0, 960,
 80, NULL, NULL, NULL, NULL, '1', 1, 1)
ON DUPLICATE KEY UPDATE
 `section_id` = VALUES(`section_id`),
 `label` = VALUES(`label`),
 `uitype_id` = VALUES(`uitype_id`),
 `sort_order` = VALUES(`sort_order`);

INSERT INTO `t1_core_filter_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `special_access`, `created_by`, `owner`)
VALUES
(895, 295, 'all', 'All API Accounts', 'bi bi-key-fill',
 '["name","api_plane","bound_user_id","profile_id","access_id","rate_limit","last_used_at","special_access"]',
 'id', 'ASC', 20, 1, 1, 'public', 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`),
 `visible_fields` = VALUES(`visible_fields`);
