-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Forms - System Filters (Module 145)
-- Default system views on the unified append-only form & consent ledger
-- ============================================================================

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `created_by`, `owner`)
VALUES
(145, 'all', 'All Form Submissions', 'bi bi-ui-checks-grid',
 CONCAT(
   '["form_key","form_type","first_name","last_name","email",',
   '"submission_status","ip_address","occurred_at","campaign_public_name","source"]'
 ),
 'occurred_at', 'DESC', 15, 1, 1, 'public', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `default_sort` = VALUES(`default_sort`),
    `default_order` = VALUES(`default_order`),
    `conditions` = VALUES(`conditions`);
