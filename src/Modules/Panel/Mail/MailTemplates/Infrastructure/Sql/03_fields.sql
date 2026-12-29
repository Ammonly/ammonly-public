-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Email Templates (#22): Fields
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, `is_sortable`, `is_filterable`, `is_mandatory`,
 `is_unique`, `is_system`, `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`, `validation_rules`, `filter_options`,
 `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
(22, 'id', 'mt.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 5, 2201, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(22, 'name', 'mt.name', 'Template Name', 1001, 1, 1, 1, 0, 0, 0, 10, 2201, NULL, NULL, NULL, NULL, NULL, NULL,
 '{"is_link":true}', NULL, NULL, 'Enter template name...', 1, 1, 1),
(22, 'code', 'mt.code', 'Label', 1001, 1, 1, 1, 0, 0, 0, 20, 2201, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 'e.g. PASSWORD_RESET', 1, 1, 1),
(22, 'category', 'mt.category', 'Category', 1001, 1, 1, 1, 0, 0, 0, 25, 2201, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 'general', 'system / alerts / general', 1, 1, 1),
(22, 'subject', 'mt.subject', 'Subject', 1001, 1, 1, 1, 0, 0, 0, 30, 2201, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'Enter message subject...', 1, 1, 1),
(22, 'body_html', 'mt.body_html', 'Template Design', 1019, 0, 0, 1, 0, 0, 0, 40, 2201, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(22, 'body_text', 'mt.body_text', 'Plain Text Content', 1002, 0, 0, 0, 0, 0, 0, 45, 2201, NULL, NULL, NULL, NULL, NULL,
 NULL, '{"is_visible_create":false,"is_visible_edit":false,"is_visible_detail":false}', NULL, NULL, NULL, 1, 1, 1),
(22, 'smtp_id', 'mt.smtp_id', 'SMTP Server', 7001, 1, 1, 0, 0, 0, 0, 50, 2201, NULL, 'mail_smtp',
 't1_mod_mail_smtp_records', 'id', 'name', NULL, NULL, NULL, NULL, 'Select SMTP server...', 1, 1, 1),
(22, 'language_code', 'mt.language_code', 'Language', 6001, 1, 1, 1, 0, 0, 0, 60, 2201, 8, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, 'pl', NULL, 1, 1, 1),
(22, 'dispatch_mode', 'mt.dispatch_mode', 'Dispatch Mode', 6001, 1, 1, 1, 0, 0, 0, 70, 2201, 14, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 'automatic', NULL, 1, 1, 1),
(22, 'description', 'mt.description', 'Description', 1002, 0, 1, 0, 0, 0, 0, 75, 2201, NULL, NULL, NULL, NULL, NULL,
 NULL, '{"is_visible_create":false,"is_visible_edit":false,"is_visible_detail":false}', NULL, NULL, NULL, 1, 1, 1),
(22, 'status', 'mt.status', 'Status', 6001, 1, 1, 1, 0, 0, 0, 80, 2201, 161, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 'active', NULL, 1, 1, 1),
(22, 'special_access', 'mt.special_access', 'Special Access', 6001, 1, 1, 0, 0, 1, 1, 960, 2201, 80, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(22, 'created_at', 'mt.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 10, 2203, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(22, 'owner', 'mt.owner', 'Owner', 7004, 1, 1, 1, 0, 1, 0, 20, 2203, NULL, 'users', 't1_mod_users_records', 'id',
 'username', NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_system` = VALUES(`is_system`), `is_readonly` = VALUES(`is_readonly`),
 `default_value` = VALUES(`default_value`), `placeholder` = VALUES(`placeholder`), `sort_order` = VALUES(`sort_order`);
