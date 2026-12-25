-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Inquiries - Fields (Module 102)
-- ============================================================================

INSERT INTO `p_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`,
 `validation_rules`, `filter_options`, `default_value`, `placeholder`,
 `special_access`, `created_by`, `owner`)
VALUES
-- Section 10201: Basic Information
(102, 'inquiry_number', 'inq.inquiry_number', 'Inquiry Number', 1005,
 1, 1, 1, 1, 0, 1, 10, 10201, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'INQ/2026/00001',
 1, 1, 1),
(102, 'subject', 'inq.subject', 'Subject', 1001,
 1, 1, 1, 0, 0, 0, 20, 10201, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Customer product or quote question',
 1, 1, 1),
(102, 'inquiry_status', 'inq.inquiry_status', 'Inquiry Status', 6001,
 1, 1, 1, 0, 0, 0, 30, 10201, 240, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'new', NULL,
 1, 1, 1),
(102, 'inquiry_source', 'inq.inquiry_source', 'Source', 6001,
 1, 1, 1, 0, 0, 0, 40, 10201, 241, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'shop_pdp', NULL,
 1, 1, 1),
(102, 'inquiry_priority', 'inq.inquiry_priority', 'Priority', 6001,
 1, 1, 0, 0, 0, 0, 50, 10201, 242, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'medium', NULL,
 1, 1, 1),
(102, 'tags', 'inq.tags', 'Tags', 6013,
 0, 1, 0, 0, 0, 0, 60, 10201, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Select or enter tag...',
 1, 1, 1),

-- Section 10202: Customer & Context
(102, 'contact_id', 'inq.contact_id', 'Contact', 7001,
 1, 1, 0, 0, 0, 0, 10, 10202, NULL, 'contacts',
 'c_mod_contacts_records', 'id', 'formatted_name', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(102, 'company_id', 'inq.company_id', 'Company', 7001,
 1, 1, 0, 0, 0, 0, 20, 10202, NULL, 'companies',
 'c_mod_companies_records', 'id', 'name', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(102, 'partner_id', 'inq.partner_id', 'Partner', 7001,
 1, 1, 0, 0, 0, 0, 25, 10202, NULL, 'partners',
 'c_mod_partners_records', 'id', 'name', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(102, 'product_id', 'inq.product_id', 'Product', 7001,
 1, 1, 0, 0, 0, 0, 30, 10202, NULL, 'products',
 'c_mod_products_records', 'id', 'product_name', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(102, 'service_id', 'inq.service_id', 'Service', 7001,
 1, 1, 0, 0, 0, 0, 40, 10202, NULL, 'services',
 'c_mod_services_records', 'id', 'service_name', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(102, 'opportunity_id', 'inq.opportunity_id', 'Opportunity', 7001,
 1, 1, 0, 0, 0, 0, 50, 10202, NULL, 'opportunities',
 'c_mod_opportunities_records', 'id', 'subject', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(102, 'campaign_id', 'inq.campaign_id', 'Campaign', 7001,
 1, 1, 0, 0, 0, 0, 55, 10202, NULL, 'campaigns',
 'c_mod_campaigns_records', 'id', 'name', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(102, 'requester_first_name', 'inq.requester_first_name', 'First Name', 1001,
 1, 1, 0, 0, 0, 0, 60, 10202, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(102, 'requester_last_name', 'inq.requester_last_name', 'Last Name', 1001,
 1, 1, 0, 0, 0, 0, 70, 10202, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(102, 'requester_email', 'inq.requester_email', 'Customer Email', 1003,
 1, 1, 0, 0, 0, 0, 80, 10202, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'customer@example.com',
 1, 1, 1),
(102, 'requester_phone', 'inq.requester_phone', 'Phone', 1006,
 1, 1, 0, 0, 0, 0, 90, 10202, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),

-- Section 10203: Question & Public FAQ
(102, 'question_body', 'inq.question_body', 'Question', 1002,
 0, 0, 1, 0, 0, 0, 10, 10203, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Detailed customer question',
 1, 1, 1),
(102, 'public_answer', 'inq.public_answer', 'Public FAQ Answer', 1002,
 0, 0, 0, 0, 0, 0, 20, 10203, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Answer shown when published on PDP FAQ',
 1, 1, 1),
(102, 'is_public_faq', 'inq.is_public_faq', 'Publish as Public FAQ', 5001,
 1, 1, 0, 0, 0, 0, 30, 10203, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL,
 1, 1, 1),
(102, 'shop_inquiry_id', 'inq.shop_inquiry_id', 'Storefront Inquiry ID', 2001,
 1, 1, 0, 0, 1, 1, 40, 10203, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),

-- Section 10204: SLA & Resolution
(102, 'first_response_at', 'inq.first_response_at', 'First Response At', 4002,
 1, 1, 0, 0, 0, 1, 10, 10204, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(102, 'resolved_at', 'inq.resolved_at', 'Resolved At', 4002,
 1, 1, 0, 0, 0, 1, 20, 10204, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),

-- Section 10205: System
(102, 'id', 'inq.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, 10205, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(102, 'owner', 'inq.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 910, 10205, NULL, 'system_users',
 'c_mod_users_records', 'id', 'username', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(102, 'co_owners', 'inq.co_owners', 'Co-owners', 7005,
 0, 1, 0, 0, 0, 0, 920, 10205, NULL, 'system_users',
 'c_mod_users_records', 'id', 'username', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(102, 'created_by', 'inq.created_by', 'Created By', 7004,
 1, 1, 0, 0, 1, 1, 930, 10205, NULL, 'system_users',
 'c_mod_users_records', 'id', 'username', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(102, 'created_at', 'inq.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 940, 10205, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(102, 'updated_at', 'inq.updated_at', 'Updated At', 4002,
 1, 1, 1, 0, 1, 1, 950, 10205, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(102, 'special_access', 'inq.special_access', 'Special Access', 6010,
 1, 1, 0, 0, 1, 1, 960, 10205, 80, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL,
 1, 1, 1),
(102, 'status', 'inq.status', 'Status', 1001,
 1, 1, 0, 0, 0, 0, 970, 10205, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'active', NULL,
 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `section_id` = VALUES(`section_id`),
    `uitype_id` = VALUES(`uitype_id`),
    `picklist_id` = VALUES(`picklist_id`),
    `relation_module` = VALUES(`relation_module`),
    `relation_table` = VALUES(`relation_table`),
    `relation_key` = VALUES(`relation_key`),
    `relation_label` = VALUES(`relation_label`);

UPDATE `p_core_field_records`
SET `is_global_search` = 1
WHERE `module_id` = 102
  AND `field_key` IN ('inquiry_number', 'subject', 'requester_email', 'tags');

UPDATE `p_core_field_records`
SET `duplicate_matcher` = 'email_canonical', `duplicate_mode` = 'warn'
WHERE `module_id` = 102 AND `field_key` = 'requester_email';

UPDATE `p_core_field_records`
SET `duplicate_matcher` = 'phone_national_digits', `duplicate_mode` = 'warn'
WHERE `module_id` = 102 AND `field_key` = 'requester_phone';
