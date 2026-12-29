-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Email Queue (#23): Fields
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, `is_sortable`, `is_filterable`, `is_mandatory`,
 `is_unique`, `is_system`, `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`, `validation_rules`, `filter_options`,
 `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
(23, 'id', 'mq.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 10, 2301, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(23, 'subject', 'mq.subject', 'Subject', 1001, 1, 1, 1, 0, 0, 0, 20, 2301, NULL, NULL, NULL, NULL, NULL, NULL,
 '{"is_link":true}', NULL, NULL, NULL, 1, 1, 1),
(23, 'recipient_email', 'mq.recipient_email', 'Recipient Email', 1003, 1, 1, 1, 0, 0, 0, 30, 2301, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'user@example.com', 1, 1, 1),
(23, 'recipient_name', 'mq.recipient_name', 'Recipient Name', 1001, 0, 1, 0, 0, 0, 0, 40, 2301, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 'John Doe', 1, 1, 1),
(23, 'status', 'mq.status', 'Status', 6001, 1, 1, 1, 0, 1, 1, 50, 2301, 15, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 'pending', NULL, 1, 1, 1),
(23, 'priority', 'mq.priority', 'Priority', 6001, 1, 1, 1, 0, 0, 0, 60, 2301, 16, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, 'normal', NULL, 1, 1, 1),
(23, 'dispatch_mode', 'mq.dispatch_mode', 'Dispatch Mode', 6001, 1, 1, 1, 0, 0, 0, 70, 2301, 14, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 'automatic', NULL, 1, 1, 1),
(23, 'template_id', 'mq.template_id', 'Template', 7001, 1, 1, 0, 0, 0, 0, 80, 2301, NULL, 'mail_templates',
 't1_mod_mail_template_records', 'id', 'name', NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(23, 'smtp_id', 'mq.smtp_id', 'SMTP Server', 7001, 1, 1, 1, 0, 0, 0, 90, 2301, NULL, 'mail_smtp',
 't1_mod_mail_smtp_records', 'id', 'name', NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(23, 'attempts_count', 'mq.attempts_count', 'Attempts', 2001, 1, 1, 0, 0, 1, 1, 100, 2301, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(23, 'max_attempts', 'mq.max_attempts', 'Max Attempts', 2001, 1, 1, 0, 0, 1, 1, 110, 2301, NULL, NULL, NULL, NULL,
 NULL, NULL, '{"min":1,"max":10,"step":1}', NULL, '3', NULL, 1, 1, 1),
(23, 'scheduled_at', 'mq.scheduled_at', 'Scheduled At', 4002, 1, 1, 0, 0, 0, 0, 120, 2301, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(23, 'sent_at', 'mq.sent_at', 'Sent At', 4002, 1, 1, 0, 0, 1, 1, 130, 2301, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, 1, 1, 1),
(23, 'last_error', 'mq.last_error', 'Last Error', 1002, 0, 1, 0, 0, 1, 1, 140, 2301, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(23, 'body_html', 'mq.body_html', 'HTML Content', 1002, 0, 0, 1, 0, 0, 0, 150, 2301, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(23, 'body_text', 'mq.body_text', 'Plain Content', 1002, 0, 0, 0, 0, 0, 0, 160, 2301, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(23, 'special_access', 'mq.special_access', 'Special Access', 6001, 1, 1, 0, 0, 1, 1, 960, 2301, 80, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(23, 'created_at', 'mq.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 10, 2303, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(23, 'owner', 'mq.owner', 'Owner', 7004, 1, 1, 1, 0, 1, 0, 20, 2303, NULL, 'users', 't1_mod_users_records', 'id',
 'username', NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `is_system` = VALUES(`is_system`), `is_readonly` = VALUES(`is_readonly`),
 `default_value` = VALUES(`default_value`), `placeholder` = VALUES(`placeholder`), `sort_order` = VALUES(`sort_order`);
