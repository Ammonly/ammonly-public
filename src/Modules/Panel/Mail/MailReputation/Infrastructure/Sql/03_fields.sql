-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_field_records`
(`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `validation_rules`, `default_value`, `created_by`, `owner`)
VALUES
(58, 5802, 'id', 'mrep.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 10,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(58, 5801, 'name', 'mrep.name', 'Target Label', 1001, 1, 1, 1, 0, 0, 0, 20,
 NULL, NULL, NULL, NULL, NULL, '{"is_link":true}', NULL, 1, 1),
(58, 5801, 'target_type', 'mrep.target_type', 'Target Type', 6001, 1, 1, 1, 0, 0, 0, 30,
 5801, NULL, NULL, NULL, NULL, NULL, 'domain', 1, 1),
(58, 5801, 'target_value', 'mrep.target_value', 'Domain / IP / Email', 1001, 1, 1, 1, 0, 0, 0, 40,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(58, 5801, 'effective_status', 'mrep.effective_status', 'Effective Status', 6001, 1, 1, 1, 0, 0, 0, 50,
 5802, NULL, NULL, NULL, NULL, NULL, 'neutral', 1, 1),
(58, 5801, 'computed_status', 'mrep.computed_status', 'Automated Status', 6001, 1, 1, 0, 0, 1, 1, 60,
 5802, NULL, NULL, NULL, NULL, NULL, 'neutral', 1, 1),
(58, 5801, 'user_trusted', 'mrep.user_trusted', 'Trusted by User', 5001, 1, 1, 0, 0, 0, 0, 70,
 NULL, NULL, NULL, NULL, NULL, NULL, '0', 1, 1),
(58, 5801, 'admin_override', 'mrep.admin_override', 'Admin Override Policy', 6001, 1, 1, 0, 0, 0, 0, 80,
 5803, NULL, NULL, NULL, NULL, NULL, 'none', 1, 1),
(58, 5801, 'override_reason', 'mrep.override_reason', 'Override Justification', 1002, 0, 0, 0, 0, 0, 0, 90,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(58, 5801, 'incidents_window_count', 'mrep.incidents_window_count', 'Incidents (90d)', 2001, 1, 1, 0, 0, 1, 1, 100,
 NULL, NULL, NULL, NULL, NULL, NULL, '0', 1, 1),
(58, 5801, 'last_incident_at', 'mrep.last_incident_at', 'Last Incident At', 4002, 1, 1, 0, 0, 1, 1, 110,
 NULL, NULL, NULL, NULL, NULL, '{"is_visible_create":false,"is_visible_edit":false}', NULL, 1, 1),
(58, 5801, 'last_incident_summary', 'mrep.last_incident_summary', 'Last Incident Summary', 1002, 0, 0, 0, 0, 1, 1, 120,
 NULL, NULL, NULL, NULL, NULL, '{"is_visible_create":false,"is_visible_edit":false}', NULL, 1, 1),
(58, 5802, 'special_access', 'mrep.special_access', 'Special Access', 6001, 1, 1, 0, 0, 1, 1, 960,
 80, NULL, NULL, NULL, NULL, NULL, '1', 1, 1)
ON DUPLICATE KEY UPDATE
  `section_id` = VALUES(`section_id`),
  `label` = VALUES(`label`),
  `sort_order` = VALUES(`sort_order`),
  `uitype_id` = VALUES(`uitype_id`),
  `picklist_id` = VALUES(`picklist_id`);
