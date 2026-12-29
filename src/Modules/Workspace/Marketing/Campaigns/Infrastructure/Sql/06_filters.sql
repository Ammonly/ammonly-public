-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Campaigns - System Filters (Module 105)
-- ============================================================================

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `created_by`, `owner`)
VALUES
(105, 'all', 'All Campaigns', 'bi bi-megaphone',
 CONCAT(
   '["campaign_no","name","public_name","campaign_category","campaign_status",',
   '"start_date","end_date","budget_planned","actual_cost"]'
 ),
 'id', 'DESC', 15, 1, 1, 'public', NULL, 1, 1),
(105, 'active', 'Active Campaigns', 'bi bi-play-circle text-success',
 CONCAT(
   '["campaign_no","name","public_name","campaign_category","campaign_status",',
   '"start_date","end_date","target_contacts_goal"]'
 ),
 'start_date', 'DESC', 15, 0, 1, 'public',
 '[{"field":"campaign_status","operator":"eq","value":"active"}]', 1, 1),
(105, 'newsletter_campaigns', 'Newsletter Campaigns', 'bi bi-envelope-paper text-primary',
 '["campaign_no","name","public_name","campaign_status","start_date","end_date","target_contacts_goal"]',
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"campaign_category","operator":"eq","value":"newsletter"}]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `default_sort` = VALUES(`default_sort`),
    `default_order` = VALUES(`default_order`),
    `conditions` = VALUES(`conditions`);
