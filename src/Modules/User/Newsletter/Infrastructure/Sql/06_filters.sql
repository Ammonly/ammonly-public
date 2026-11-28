-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Newsletter - System Filters (Module 95)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `co_owners`, `created_by`, `owner`)
VALUES
(95, 'all', 'All', 'bi bi-envelope-paper',
 CONCAT(
   '["first_name","last_name","email","categories","newsletter_status",',
   '"related_party_ref","contact_id","source","confirmed_at","special_access"]'
 ),
 'created_at', 'DESC', 15, 1, 1, 'public', NULL, NULL, 1, 1),
(95, 'subscribed', 'Active Subscribers', 'bi bi-check-circle text-success',
 CONCAT(
   '["first_name","last_name","email","categories","newsletter_status",',
   '"related_party_ref","contact_id","confirmed_at"]'
 ),
 'confirmed_at', 'DESC', 15, 0, 1, 'public',
 '[{"field":"newsletter_status","operator":"eq","value":"subscribed"}]', NULL, 1, 1),
(95, 'pending_confirmation', 'Pending Confirmation', 'bi bi-hourglass-split text-warning',
 '["first_name","last_name","email","categories","newsletter_status","source","subscribed_at"]',
 'created_at', 'DESC', 15, 0, 1, 'public',
 '[{"field":"newsletter_status","operator":"eq","value":"pending_confirmation"}]', NULL, 1, 1),
(95, 'unsubscribed', 'Unsubscribed', 'bi bi-slash-circle text-secondary',
 '["first_name","last_name","email","newsletter_status","unsubscribed_at","source"]',
 'unsubscribed_at', 'DESC', 15, 0, 1, 'public',
 '[{"field":"newsletter_status","operator":"eq","value":"unsubscribed"}]', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `default_sort` = VALUES(`default_sort`),
    `default_order` = VALUES(`default_order`),
    `conditions` = VALUES(`conditions`);
