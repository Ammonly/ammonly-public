-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Inquiries - Filters (Module 102)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `co_owners`, `created_by`, `owner`)
VALUES
(102, 'all', 'All Inquiries', 'bi bi-chat-square-text',
 '["inquiry_number","subject","inquiry_status","inquiry_priority","contact_id","product_id","owner","created_at"]',
 'created_at', 'DESC', 15, 1, 1, 'public', NULL, NULL, 1, 1),
(102, 'open_inquiries', 'Open Inquiries', 'bi bi-envelope-open',
 '["inquiry_number","subject","inquiry_status","inquiry_priority","contact_id","requester_email","owner"]',
 'created_at', 'DESC', 15, 0, 1, 'public',
 '[{"field":"inquiry_status","operator":"in","value":["new","in_progress","waiting_customer"]}]',
 NULL, 1, 1),
(102, 'unanswered', 'Unanswered', 'bi bi-exclamation-circle',
 '["inquiry_number","subject","inquiry_priority","contact_id","requester_email","created_at"]',
 'created_at', 'DESC', 15, 0, 1, 'public',
 '[{"field":"inquiry_status","operator":"equals","value":"new"}]',
 NULL, 1, 1),
(102, 'faq_published', 'Published FAQ', 'bi bi-patch-check',
 '["inquiry_number","subject","product_id","service_id","inquiry_status","updated_at"]',
 'updated_at', 'DESC', 15, 0, 1, 'public',
 '[{"field":"is_public_faq","operator":"equals","value":"1"}]',
 NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `default_sort` = VALUES(`default_sort`),
    `default_order` = VALUES(`default_order`),
    `conditions` = VALUES(`conditions`);
