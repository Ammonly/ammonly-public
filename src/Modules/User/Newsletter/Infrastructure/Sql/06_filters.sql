-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Newsletter - System Filters (Module 95)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `created_by`, `owner`)
VALUES
(95, 'all', 'All Events', 'bi bi-envelope-paper',
 CONCAT(
   '["contact_id","campaign_id","campaign_public_name","newsletter_status",',
   '"requested_action","error_reason","source","occurred_at","ip_address"]'
 ),
 'occurred_at', 'DESC', 15, 1, 1, 'public', NULL, 1, 1),
(95, 'confirmed', 'Confirmed', 'bi bi-check-circle text-success',
 '["contact_id","campaign_id","campaign_public_name","newsletter_status","source","occurred_at","ip_address"]',
 'occurred_at', 'DESC', 15, 0, 1, 'public',
 '[{"field":"newsletter_status","operator":"eq","value":"confirmed"}]', 1, 1),
(95, 'subscribed', 'Subscribed (Pending DOI)', 'bi bi-envelope-plus text-azure',
 '["contact_id","campaign_id","campaign_public_name","newsletter_status","source","occurred_at","ip_address"]',
 'occurred_at', 'DESC', 15, 0, 1, 'public',
 '[{"field":"newsletter_status","operator":"eq","value":"subscribed"}]', 1, 1),
(95, 'unsubscribed', 'Cancelled', 'bi bi-slash-circle text-secondary',
 '["contact_id","campaign_id","campaign_public_name","newsletter_status","source","occurred_at"]',
 'occurred_at', 'DESC', 15, 0, 1, 'public',
 '[{"field":"newsletter_status","operator":"eq","value":"unsubscribed"}]', 1, 1),
(95, 'errors', 'Errors', 'bi bi-exclamation-octagon text-danger',
 CONCAT(
   '["contact_id","campaign_public_name","newsletter_status",',
   '"requested_action","error_reason","source","occurred_at"]'
 ),
 'occurred_at', 'DESC', 15, 0, 1, 'public',
 '[{"field":"newsletter_status","operator":"eq","value":"error"}]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `default_sort` = VALUES(`default_sort`),
    `default_order` = VALUES(`default_order`),
    `conditions` = VALUES(`conditions`);
