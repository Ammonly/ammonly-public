-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Mail - Field Definitions (Module 67)
-- ============================================================================

INSERT INTO `p_core_field_records`
(`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `created_by`, `owner`)
VALUES
(67, 6701, 'body_html', 'eml.body_html', 'Content', 1002, 0, 0, 1, 0, 0, 0, 10, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(67, 6703, 'id', 'eml.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 15, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(67, 6701, 'subject', 'eml.subject', 'Subject', 1001, 1, 1, 1, 0, 0, 0, 20, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'e.g. Server outage...', 1, 1),
(67, 6701, 'from_email', 'eml.from_email', 'Sender (Email)', 1003, 1, 1, 1, 0, 0, 0, 30, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'customer@example.com', 1, 1),
(67, 6701, 'from_name', 'eml.from_name', 'Sender (Name)', 1001, 1, 1, 0, 0, 0, 0, 35, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'John Doe', 1, 1),
(67, 6701, 'to_email', 'eml.to_email', 'Recipient (Email)', 1001, 1, 1, 1, 0, 0, 0, 40, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'helpdesk@example.com', 1, 1),
(67, 6701, 'mailbox_id', 'eml.mailbox_id', 'Mailbox', 7001, 1, 1, 1, 0, 0, 0, 50, NULL,
 'user_mailboxes', 'c_mod_user_mailboxes_records', 'id', 'name', NULL, NULL, NULL, NULL, NULL, 1, 1),
(67, 6701, 'direction', 'eml.direction', 'Direction', 6001, 1, 1, 1, 0, 0, 0, 60, 165,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'inbound', NULL, 1, 1),
(67, 6701, 'email_status', 'eml.email_status', 'Status', 6001, 1, 1, 1, 0, 0, 0, 70, 166,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'received', NULL, 1, 1),
(67, 6701, 'received_at', 'eml.received_at', 'Received At', 4002, 1, 1, 1, 0, 0, 0, 80, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(67, 6702, 'contact_id', 'eml.contact_id', 'Contact', 7001, 1, 1, 0, 0, 0, 0, 90, NULL,
 'contacts', 'c_mod_contacts_records', 'id', 'first_name,last_name', NULL, NULL, NULL, NULL, NULL, 1, 1),
(67, 6702, 'company_id', 'eml.company_id', 'Company', 7001, 1, 1, 0, 0, 0, 0, 100, NULL,
 'companies', 'c_mod_companies_records', 'id', 'name', NULL, NULL, NULL, NULL, NULL, 1, 1),
(67, 6702, 'ticket_id', 'eml.ticket_id', 'Ticket', 7001, 1, 1, 0, 0, 0, 0, 110, NULL,
 'tickets', 'c_mod_tickets_records', 'id', 'ticket_no,subject', NULL, NULL, NULL, NULL, NULL, 1, 1),
(67, 6703, 'owner', 'eml.owner', 'Owner', 7004, 1, 1, 0, 0, 0, 0, 910, NULL,
 'system_users', 'c_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1),
(67, 6703, 'created_by', 'eml.created_by', 'Created By', 7004, 1, 1, 0, 0, 1, 1, 920, NULL,
 'system_users', 'c_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1),
(67, 6703, 'created_at', 'eml.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 930, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(67, 6703, 'special_access', 'eml.special_access', 'Access', 6001, 1, 1, 0, 0, 1, 1, 960, 80,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `section_id` = VALUES(`section_id`),
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `uitype_id` = VALUES(`uitype_id`),
    `picklist_id` = VALUES(`picklist_id`),
    `default_value` = VALUES(`default_value`);
