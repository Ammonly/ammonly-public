-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Security - Metadata for Module 285 (sso_providers)
-- ============================================================================

INSERT INTO `t1_core_module_records`
(`id`, `type`, `name`, `tier_id`, `tier`, `system_key`, `is_panel_managed`, `label`, `route_url`, `api_endpoint`,
 `icon_class`, `version`, `is_active`, `has_list`, `has_grid`, `default_view`, `description`, `table_name`,
 `table_alias`, `primary_key`, `allowed_hosts`, `created_by`, `owner`)
VALUES
(285, 'crud', 'sso_providers', 1, 'panel', 'panel.sso_providers', 1, 'SSO Providers',
 '/security/sso-providers', '/api/v1/engine/sso_providers/list', 'bi bi-person-check', '1.0.0', 1, 1, 0, 'list',
 'SAML 2.0 and OpenID Connect federated identity providers manager',
 't1_mod_sso_providers', 'ssop', 'id', '[1]', 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`),
 `route_url` = VALUES(`route_url`),
 `api_endpoint` = VALUES(`api_endpoint`),
 `icon_class` = VALUES(`icon_class`),
 `table_name` = VALUES(`table_name`),
 `table_alias` = VALUES(`table_alias`);

INSERT INTO `t1_core_section_records`
(`module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(285, 'basic', 'Basic Information', 'bi bi-shield-check', 10, 1, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `sort_order` = VALUES(`sort_order`);

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `created_by`, `owner`)
VALUES
(285, 'id', 'ssop.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 900,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(285, 'display_name', 'ssop.display_name', 'Provider Name', 1001, 1, 1, 1, 0, 0, 0, 10,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Corporate SSO', 1, 1),
(285, 'slug', 'ssop.slug', 'Slug', 1001, 1, 1, 1, 1, 0, 0, 20,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'corporate-oidc', 1, 1),
(285, 'protocol', 'ssop.protocol', 'Protocol', 1001, 1, 1, 1, 0, 0, 0, 30,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'oidc', 'oidc | saml2', 1, 1),
(285, 'issuer_url', 'ssop.issuer_url', 'Issuer URL', 1001, 1, 1, 0, 0, 0, 0, 40,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(285, 'discovery_url', 'ssop.discovery_url', 'Discovery URL', 1001, 0, 1, 0, 0, 0, 0, 50,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(285, 'client_id', 'ssop.client_id', 'Client ID', 1001, 1, 1, 0, 0, 0, 0, 60,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(285, 'saml_entity_id', 'ssop.saml_entity_id', 'SAML IdP Entity ID', 1001, 0, 1, 0, 0, 0, 0, 70,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(285, 'saml_sso_url', 'ssop.saml_sso_url', 'SAML SSO URL', 1001, 0, 0, 0, 0, 0, 0, 80,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(285, 'mfa_policy', 'ssop.mfa_policy', 'MFA Policy', 1001, 1, 1, 1, 0, 0, 0, 90,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'adaptive', 'adaptive | trust_idp | require_local', 1, 1),
(285, 'jit_enabled', 'ssop.jit_enabled', 'JIT Provisioning', 5001, 1, 1, 0, 0, 0, 0, 100,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1),
(285, 'sort_order', 'ssop.sort_order', 'Sort Order', 2001, 1, 0, 0, 0, 0, 0, 110,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '10', NULL, 1, 1),
(285, 'special_access', 'ssop.special_access', 'Access', 6001, 1, 1, 0, 0, 1, 1, 960,
 80, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1),
(285, 'created_at', 'ssop.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 940,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(285, 'updated_at', 'ssop.updated_at', 'Updated At', 4002, 1, 1, 0, 0, 1, 1, 950,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(285, 'created_by', 'ssop.created_by', 'Created By', 7004, 1, 1, 0, 0, 1, 1, 930,
 NULL, 'users', 't1_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1),
(285, 'owner', 'ssop.owner', 'Owner', 7004, 1, 1, 0, 0, 0, 0, 910,
 NULL, 'users', 't1_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `sort_order` = VALUES(`sort_order`);

UPDATE `t1_core_field_records` f
JOIN `t1_core_section_records` s ON s.module_id = f.module_id AND s.name = 'basic'
SET f.section_id = s.id
WHERE f.module_id = 285;

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `special_access`, `created_by`, `owner`)
VALUES
(285, 'all', 'All SSO Providers', 'bi bi-person-check',
 '["display_name","slug","protocol","mfa_policy","jit_enabled","special_access"]', 'sort_order', 'ASC',
 20, 1, 1, 'public', 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `visible_fields` = VALUES(`visible_fields`);
