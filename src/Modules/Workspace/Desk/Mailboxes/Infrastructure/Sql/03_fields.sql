-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Mail - Field Definitions for Module 57 (user_mailboxes)
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `created_by`, `owner`)
VALUES
(57, 5702, 'id', 'cmbox.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 10,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(57, 5701, 'name', 'cmbox.name', 'Name', 1001, 1, 1, 1, 0, 0, 0, 20,
 NULL, NULL, NULL, NULL, NULL, NULL, '{"is_link":true}', NULL, NULL, 'e.g. My Business Mailbox', 1, 1),
(57, 5701, 'email', 'cmbox.email', 'Email', 1003, 1, 1, 1, 0, 0, 0, 30,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'john.doe@example.com', 1, 1),
(57, 5701, 'from_name', 'cmbox.from_name', 'Sender Name', 1001, 1, 1, 1, 0, 0, 0, 40,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'John Doe', 1, 1),
(57, 5701, 'mail_server_id', 'cmbox.mail_server_id', 'Mail Server', 7001, 1, 1, 1, 0, 0, 0, 50,
 NULL, 'mail_servers', 't2_mod_mail_servers_records', 'id', 'name', NULL, NULL, NULL, '1', NULL, 1, 1),
(57, 5701, 'auth_method', 'cmbox.auth_method', 'Authentication Method', 6001, 1, 1, 1, 0, 0, 0, 55,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'password', NULL, 1, 1),
(57, 5701, 'oauth_integration_id', 'cmbox.oauth_integration_id', 'OAuth 2.0 Integration', 7001, 0, 1, 0, 0, 0, 0, 58,
 NULL, 'integrations', 't1_mod_integrations_records', 'id', 'name', NULL, NULL, NULL, NULL, NULL, 1, 1),
(57, 5701, 'username', 'cmbox.username', 'Username / Login', 1001, 1, 1, 1, 0, 0, 0, 60,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'john.doe@example.com', 1, 1),
(57, 5701, 'password', 'cmbox.password', 'Mailbox Password', 1008, 0, 0, 0, 0, 0, 0, 70,
 NULL, NULL, NULL, NULL, NULL, NULL, '{"is_visible_detail":false}', NULL, NULL, NULL, 1, 1),
(57, 5701, 'smime_sign_default', 'cmbox.smime_sign_default', 'Sign Outgoing by Default (S/MIME)', 5001, 0, 1, 0, 0,
 0, 0, 75, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1),
(57, 5701, 'is_shared', 'cmbox.is_shared', 'Shared Mailbox', 5001, 1, 1, 0, 0, 0, 0, 80,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1),
(57, 5701, 'sync_status', 'cmbox.sync_status', 'Status', 1001, 1, 1, 0, 0, 1, 1, 90,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'ok', NULL, 1, 1),
(57, 5701, 'last_sync_at', 'cmbox.last_sync_at', 'Last Synchronized At', 4002, 1, 1, 0, 0, 1, 1, 100,
 NULL, NULL, NULL, NULL, NULL, NULL, '{"is_visible_create":false,"is_visible_edit":false}', NULL, NULL, NULL, 1, 1),
(57, 5701, 'status', 'cmbox.status', 'Status', 6001, 1, 1, 1, 0, 0, 0, 110,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'active', NULL, 1, 1),
(57, 5702, 'special_access', 'cmbox.special_access', 'Access', 6001, 1, 1, 0, 0, 1, 1, 120,
 80, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1),
(57, 5702, 'created_by', 'cmbox.created_by', 'Created By', 7004, 1, 1, 0, 0, 1, 1, 130,
 NULL, 'system_users', 't2_mod_users_records', 'id', 'username', NULL,
 '{"is_visible_create":false,"is_visible_edit":false}', NULL, NULL, NULL, 1, 1),
(57, 5702, 'owner', 'cmbox.owner', 'Owner', 7004, 1, 1, 0, 0, 0, 0, 140,
 NULL, 'system_users', 't2_mod_users_records', 'id', 'username', NULL,
 '{"is_visible_create":false,"is_visible_edit":false}', NULL, NULL, NULL, 1, 1),
(57, 5702, 'co_owners', 'cmbox.co_owners', 'Co-owners', 7005, 0, 1, 0, 0, 0, 0, 150,
 NULL, 'system_users', 't2_mod_users_records', 'id', 'username', NULL,
 '{"is_visible_create":false,"is_visible_edit":false}', NULL, NULL, NULL, 1, 1),
(57, 5702, 'created_at', 'cmbox.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 160,
 NULL, NULL, NULL, NULL, NULL, NULL, '{"is_visible_create":false,"is_visible_edit":false}', NULL, NULL, NULL, 1, 1),
(57, 5702, 'updated_at', 'cmbox.updated_at', 'Updated At', 4002, 1, 1, 1, 0, 1, 1, 170,
 NULL, NULL, NULL, NULL, NULL, NULL, '{"is_visible_create":false,"is_visible_edit":false}', NULL, NULL, NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `section_id` = VALUES(`section_id`),
    `label` = VALUES(`label`),
    `is_mandatory` = VALUES(`is_mandatory`),
    `sort_order` = VALUES(`sort_order`),
    `uitype_id` = VALUES(`uitype_id`),
    `picklist_id` = VALUES(`picklist_id`),
    `default_value` = VALUES(`default_value`);
