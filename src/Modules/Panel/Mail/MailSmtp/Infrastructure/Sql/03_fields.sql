-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module SMTP Servers (#21): Fields
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, `is_sortable`, `is_filterable`, `is_mandatory`,
 `is_unique`, `is_system`, `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`, `validation_rules`, `filter_options`,
 `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
(21, 'id', 'ms.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 10, 2101, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(21, 'name', 'ms.name', 'Server Name', 1001, 1, 1, 1, 0, 0, 0, 20, 2101, NULL, NULL, NULL, NULL, NULL, NULL,
 '{"is_link":true}', NULL, NULL, 'e.g. Primary Company SMTP', 1, 1, 1),
(21, 'host', 'ms.host', 'SMTP Host', 1001, 1, 1, 1, 0, 0, 0, 30, 2101, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 'smtp.example.com', 1, 1, 1),
(21, 'port', 'ms.port', 'Port', 6001, 1, 1, 1, 0, 0, 0, 40, 2101, 184, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '587',
 NULL, 1, 1, 1),
(21, 'security', 'ms.security', 'Security', 6001, 1, 1, 1, 0, 0, 0, 50, 2101, 12, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 'tls', NULL, 1, 1, 1),
(21, 'auth_method', 'ms.auth_method', 'Auth Method', 6001, 1, 1, 1, 0, 0, 0, 60, 2101, 13, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, 'login', NULL, 1, 1, 1),
(21, 'username', 'ms.username', 'Username', 1001, 1, 1, 1, 0, 0, 0, 70, 2101, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'smtp_user', 1, 1, 1),
(21, 'password', 'ms.password', 'Password', 1008, 0, 0, 1, 0, 0, 0, 80, 2101, NULL, NULL, NULL, NULL, NULL, NULL,
 '{"is_visible_detail":false}', NULL, NULL, NULL, 1, 1, 1),
(21, 'from_email', 'ms.from_email', 'From Email', 1003, 1, 1, 1, 0, 0, 0, 90, 2101, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, 'noreply@example.com', 1, 1, 1),
(21, 'from_name', 'ms.from_name', 'From Name', 1001, 1, 1, 1, 0, 0, 0, 100, 2101, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, 'Ammonly System', 1, 1, 1),
(21, 'reply_to_email', 'ms.reply_to_email', 'Reply-To Email', 1003, 0, 1, 0, 0, 0, 0, 110, 2101, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'support@example.com', 1, 1, 1),
(21, 'timeout_seconds', 'ms.timeout_seconds', 'Timeout (sec)', 2001, 0, 0, 1, 0, 0, 0, 120, 2101, NULL, NULL, NULL,
 NULL, NULL, NULL, '{"min":5,"max":120,"step":5}', NULL, '30', NULL, 1, 1, 1),
(21, 'is_default', 'ms.is_default', 'Default Server', 5001, 1, 1, 0, 0, 0, 0, 130, 2101, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(21, 'special_access', 'ms.special_access', 'Special Access', 6001, 1, 1, 0, 0, 1, 1, 960, 2101, 80, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(21, 'created_at', 'ms.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 10, 2103, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(21, 'owner', 'ms.owner', 'Owner', 7004, 1, 1, 1, 0, 1, 0, 20, 2103, NULL, 'users', 't1_mod_users_records', 'id',
 'username', NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_system` = VALUES(`is_system`), `is_readonly` = VALUES(`is_readonly`),
 `default_value` = VALUES(`default_value`), `placeholder` = VALUES(`placeholder`), `sort_order` = VALUES(`sort_order`);
