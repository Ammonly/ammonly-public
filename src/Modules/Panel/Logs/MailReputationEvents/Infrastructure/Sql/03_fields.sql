-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_field_records`
(`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `validation_rules`, `default_value`, `created_by`, `owner`)
VALUES
(59, 5901, 'id', 'mrepe.id', 'ID', 2003, 1, 1, 0, 0, 1, 1, 10,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(59, 5901, 'reputation_id', 'mrepe.reputation_id', 'Reputation Target', 7001, 1, 1, 1, 0, 1, 1, 20,
 NULL, 'mail_reputation', 't1_mod_mail_reputation_records', 'id', 'name', NULL, NULL, 1, 1),
(59, 5901, 'event_type', 'mrepe.event_type', 'Event Type', 1001, 1, 1, 1, 0, 1, 1, 30,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(59, 5901, 'severity', 'mrepe.severity', 'Severity', 1001, 1, 1, 1, 0, 1, 1, 40,
 NULL, NULL, NULL, NULL, NULL, NULL, 'info', 1, 1),
(59, 5901, 'summary', 'mrepe.summary', 'Summary', 1001, 1, 1, 1, 0, 1, 1, 50,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(59, 5901, 'source_email', 'mrepe.source_email', 'Source Email', 1003, 1, 1, 0, 0, 1, 1, 60,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(59, 5901, 'actor_user_id', 'mrepe.actor_user_id', 'Actor User', 7004, 1, 1, 0, 0, 1, 1, 70,
 NULL, 'users', 't1_mod_users_records', 'id', 'username', NULL, NULL, 1, 1),
(59, 5901, 'occurred_at', 'mrepe.occurred_at', 'Occurred At', 4002, 1, 1, 1, 0, 1, 1, 80,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(59, 5901, 'special_access', 'mrepe.special_access', 'Special Access', 6001, 1, 1, 0, 0, 1, 1, 960,
 80, NULL, NULL, NULL, NULL, NULL, '1', 1, 1)
ON DUPLICATE KEY UPDATE
  `section_id` = VALUES(`section_id`),
  `label` = VALUES(`label`),
  `sort_order` = VALUES(`sort_order`),
  `uitype_id` = VALUES(`uitype_id`),
  `picklist_id` = VALUES(`picklist_id`);
