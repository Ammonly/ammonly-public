-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- System Module: Admin/MailServers - Filters (Module 53)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `co_owners`, `created_by`, `owner`)
VALUES
(53, 'all', 'All', 'bi bi-server',
 '["name","code","imap_host","imap_port","smtp_host","smtp_port","is_default","is_active","special_access"]',
 'name', 'ASC', 15, 1, 1, 'public', NULL, NULL, 1, 1),
(53, 'active', 'Active', 'bi bi-check-circle',
 '["name","code","imap_host","smtp_host","is_default","is_active","special_access"]',
 'name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"is_active","operator":"=","value":1}]', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`          = VALUES(`label`),
    `icon_class`     = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`);
