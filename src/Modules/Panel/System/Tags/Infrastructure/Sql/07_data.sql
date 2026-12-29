-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- System Module: Admin/Tags - Default Tag Groups & Sample Tag Values
-- ============================================================================

INSERT INTO `t1_core_tag_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_system`, `status`,
 `special_access`, `created_by`, `owner`)
VALUES
(1, 39, 'companies_tags', 'Companies Tags', 'User tags in Companies module', 1, 'active', 1, 1, 1),
(2, 38, 'contacts_tags', 'Contacts Tags', 'User tags in Contacts module', 1, 'active', 1, 1, 1),
(3, 40, 'partners_tags', 'Partners Tags', 'User tags in Partners module', 1, 'active', 1, 1, 1),
(4, 50, 'tickets_tags', 'Tickets Tags', 'User tags in Tickets module', 1, 'active', 1, 1, 1),
(5, 86, 'opportunities_tags', 'Opportunities Tags', 'User tags in Opportunities module', 1, 'active', 1, 1, 1),
(6, 75, 'projects_tags', 'Projects Tags', 'User tags in Projects module', 1, 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`          = VALUES(`label`),
    `description`    = VALUES(`description`),
    `special_access` = VALUES(`special_access`);

INSERT INTO `t1_core_tag_value_records`
(`id`, `tag_group_id`, `module_id`, `value`, `label`, `color`, `sort_order`, `special_access`, `created_by`, `owner`)
VALUES
(1, 1, 39, 'VIP', 'VIP', 'amber', 10, 1, 1, 1),
(2, 1, 39, 'Strategic', 'Strategic', 'blue', 20, 1, 1, 1),
(3, 1, 39, 'Key Account', 'Key Account', 'green', 30, 1, 1, 1),
(4, 1, 39, 'Enterprise', 'Enterprise', 'purple', 40, 1, 1, 1),
(5, 2, 38, 'VIP', 'VIP', 'amber', 10, 1, 1, 1),
(6, 2, 38, 'Decision Maker', 'Decision Maker', 'blue', 20, 1, 1, 1),
(7, 3, 40, 'Gold Partner', 'Gold Partner', 'amber', 10, 1, 1, 1),
(8, 3, 40, 'Strategic', 'Strategic', 'blue', 20, 1, 1, 1),
(9, 4, 50, 'Urgent', 'Urgent', 'red', 10, 1, 1, 1),
(10, 4, 50, 'VIP', 'VIP', 'amber', 20, 1, 1, 1),
(11, 5, 86, 'Hot Lead', 'Hot Lead', 'red', 10, 1, 1, 1),
(12, 5, 86, 'VIP', 'VIP', 'amber', 20, 1, 1, 1),
(13, 6, 75, 'Priority', 'Priority', 'red', 10, 1, 1, 1),
(14, 6, 75, 'Deployment', 'Deployment', 'teal', 20, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`          = VALUES(`label`),
    `color`          = VALUES(`color`),
    `sort_order`     = VALUES(`sort_order`),
    `special_access` = VALUES(`special_access`);

-- Mark all primary name/title fields and tags fields as globally searchable by default
UPDATE `t1_core_field_records`
SET `is_global_search` = 1
WHERE `uitype_id` = 6013
   OR `field_key` IN (
       'name', 'title', 'subject', 'formatted_name', 'first_name', 'last_name',
       'product_name', 'service_name', 'project_name', 'stage_name', 'task_name',
       'contract_name', 'contract_number', 'ticket_no', 'ticket_number',
       'quote_number', 'order_number', 'opportunity_number', 'code',
       'username', 'label', 'tags'
   );
