-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Leads - System Filters (Module 144)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `created_by`, `owner`)
VALUES
(144, 'all', 'All Lead Submissions', 'bi bi-person-plus',
 CONCAT(
   '["company_name","full_name","email","phone","lead_type",',
   '"campaign_public_name","sync_status","created_at"]'
 ),
 'created_at', 'DESC', 15, 1, 1, 'public', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`          = VALUES(`label`),
    `icon_class`     = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `default_sort`   = VALUES(`default_sort`),
    `default_order`  = VALUES(`default_order`),
    `conditions`     = VALUES(`conditions`);
