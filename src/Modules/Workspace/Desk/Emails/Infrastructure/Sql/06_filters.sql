-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Mail - Default Filters (Module 67)
-- ============================================================================

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(67, 'all', 'All Messages', 'bi bi-envelope',
 CONCAT('["subject","from_email","to_email","relations_omnibox","mailbox_id",',
   '"direction","email_status","received_at","special_access"]'),
 'received_at', 'DESC', 15, 1, 1, 'public', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`);
