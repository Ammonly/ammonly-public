-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module DNS Servers (#1246): Fields
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, `is_sortable`, `is_filterable`, `is_mandatory`,
 `is_unique`, `is_system`, `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`, `validation_rules`, `filter_options`,
 `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
(1246, 'id', 'dns.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 10, 124601, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 1, 1, 1),
(1246, 'name', 'dns.name', 'Server Name', 1001, 1, 1, 1, 0, 0, 0, 20, 124601, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, 1, 1, 1),
(1246, 'ip_address', 'dns.ip_address', 'IP Address', 1001, 1, 1, 1, 0, 0, 0, 30, 124601, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1246, 'port', 'dns.port', 'Port', 2001, 1, 1, 0, 0, 0, 0, 40, 124601, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 '53', NULL, 1, 1, 1),
(1246, 'protocol', 'dns.protocol', 'Protocol', 1001, 1, 1, 0, 0, 0, 0, 50, 124601, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'UDP', NULL, 1, 1, 1),
(1246, 'provider', 'dns.provider', 'Provider', 1001, 1, 1, 0, 0, 0, 0, 60, 124601, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(1246, 'is_default', 'dns.is_default', 'Default', 5001, 1, 1, 0, 0, 0, 0, 70, 124601, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(1246, 'status', 'dns.status', 'Status', 1001, 1, 1, 0, 0, 0, 0, 80, 124601, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 'online', NULL, 1, 1, 1),
(1246, 'special_access', 'dns.special_access', 'Status Access', 6010, 1, 1, 0, 0, 0, 0, 90, 124601, 80, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(1246, 'created_at', 'dns.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 10, 124603, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1246, 'owner', 'dns.owner', 'Owner', 7004, 1, 1, 1, 0, 1, 0, 20, 124603, NULL, 'users', 't1_mod_users_records', 'id',
 'username', NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_system` = VALUES(`is_system`), `is_readonly` = VALUES(`is_readonly`),
 `default_value` = VALUES(`default_value`), `placeholder` = VALUES(`placeholder`), `sort_order` = VALUES(`sort_order`);
