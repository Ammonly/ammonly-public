-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Newsletter - Fields (Module 95)
-- ============================================================================

INSERT INTO `p_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`,
 `validation_rules`, `filter_options`, `default_value`, `placeholder`,
 `special_access`, `created_by`, `owner`)
VALUES
-- Section 9501: Event & Links
(95, 'contact_id', 'nwl.contact_id', 'Contact', 7001,
 1, 1, 0, 0, 0, 0, 10, 9501, NULL, 'contacts',
 'c_mod_contacts_records', 'id', 'first_name,last_name', NULL, NULL, NULL, NULL, 'Select contact...',
 1, 1, 1),
(95, 'campaign_id', 'nwl.campaign_id', 'Campaign', 7001,
 1, 1, 0, 0, 0, 0, 20, 9501, NULL, 'campaigns',
 'c_mod_campaigns_records', 'id', 'name', NULL, NULL, NULL, NULL, 'Select campaign...',
 1, 1, 1),
(95, 'newsletter_status', 'nwl.newsletter_status', 'Status', 6001,
 1, 1, 1, 0, 0, 0, 30, 9501, 220, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'subscribed', NULL,
 1, 1, 1),
(95, 'requested_action', 'nwl.requested_action', 'Requested Action', 6001,
 1, 1, 0, 0, 0, 1, 40, 9501, 952, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'subscribe', NULL,
 1, 1, 1),
(95, 'campaign_public_name', 'nwl.campaign_public_name', 'Campaign Public Name', 1001,
 1, 1, 0, 0, 0, 1, 50, 9501, NULL, NULL,
 NULL, NULL, NULL, NULL, '{"max_length":191}', NULL, NULL, NULL,
 1, 1, 1),
(95, 'error_reason', 'nwl.error_reason', 'Error Reason', 6001,
 1, 1, 0, 0, 0, 1, 60, 9501, 951, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(95, 'language_code', 'nwl.language_code', 'Language', 6001,
 1, 1, 0, 0, 0, 0, 70, 9501, 8, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'en', NULL,
 1, 1, 1),
(95, 'source', 'nwl.source', 'Event Source', 1001,
 1, 1, 0, 0, 0, 0, 80, 9501, NULL, NULL,
 NULL, NULL, NULL, NULL, '{"max_length":64}', NULL, 'crm_manual', 'crm_manual, shop_plugin...',
 1, 1, 1),

-- Section 9502: Audit & System Information
(95, 'occurred_at', 'nwl.occurred_at', 'Occurred At', 4002,
 1, 1, 0, 0, 0, 1, 110, 9502, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(95, 'ip_address', 'nwl.ip_address', 'IP Address', 1001,
 1, 1, 0, 0, 0, 1, 120, 9502, NULL, NULL,
 NULL, NULL, NULL, NULL, '{"max_length":45}', NULL, NULL, NULL,
 1, 1, 1),
(95, 'user_agent', 'nwl.user_agent', 'User Agent', 1001,
 0, 1, 0, 0, 0, 1, 130, 9502, NULL, NULL,
 NULL, NULL, NULL, NULL, '{"max_length":512}', NULL, NULL, NULL,
 1, 1, 1),
(95, 'consent_version', 'nwl.consent_version', 'Consent Clause Version', 1001,
 1, 1, 0, 0, 0, 1, 140, 9502, NULL, NULL,
 NULL, NULL, NULL, NULL, '{"max_length":32}', NULL, 'v1', NULL,
 1, 1, 1),
(95, 'event_uuid', 'nwl.event_uuid', 'Event UUID', 1001,
 1, 1, 0, 1, 1, 1, 150, 9502, NULL, NULL,
 NULL, NULL, NULL, NULL, '{"max_length":36}', NULL, NULL, NULL,
 1, 1, 1),
(95, 'raw_contact_payload_json', 'nwl.raw_contact_payload_json', 'Raw Contact Payload', 8002,
 0, 0, 0, 0, 1, 1, 160, 9502, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(95, 'id', 'nwl.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, 9502, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(95, 'is_favorite', 'is_favorite', 'Favorite', 5002,
 1, 1, 0, 0, 1, 1, 905, 9502, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(95, 'is_pinned', 'nwl.is_pinned', 'Pinned', 5003,
 1, 1, 0, 0, 0, 0, 906, 9502, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(95, 'owner', 'nwl.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 910, 9502, NULL, 'system_users',
 'c_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(95, 'co_owners', 'nwl.co_owners', 'Co-owners', 7005,
 0, 1, 0, 0, 0, 0, 920, 9502, NULL, 'system_users',
 'c_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(95, 'created_by', 'nwl.created_by', 'Created By', 7004,
 1, 1, 0, 0, 1, 1, 930, 9502, NULL, 'system_users',
 'c_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(95, 'created_at', 'nwl.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 940, 9502, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(95, 'updated_at', 'nwl.updated_at', 'Updated At', 4002,
 1, 1, 1, 0, 1, 1, 950, 9502, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(95, 'special_access', 'nwl.special_access', 'Access', 6010,
 1, 1, 0, 0, 1, 1, 960, 9502, 80, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL,
 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `column_expression` = VALUES(`column_expression`),
    `uitype_id` = VALUES(`uitype_id`),
    `picklist_id` = VALUES(`picklist_id`),
    `relation_module` = VALUES(`relation_module`),
    `section_id` = VALUES(`section_id`),
    `sort_order` = VALUES(`sort_order`),
    `validation_rules` = VALUES(`validation_rules`);

UPDATE `p_core_field_records`
SET `hidden_views` = 'create,edit,list'
WHERE `module_id` = 95
  AND `field_key` = 'raw_contact_payload_json';

UPDATE `p_core_field_records`
SET `is_global_search` = 1
WHERE `module_id` = 95
  AND `field_key` IN ('campaign_public_name', 'source', 'event_uuid');
