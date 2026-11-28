-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Documents - Filters (Module 2079)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `co_owners`, `created_by`, `owner`)
VALUES
(2079, 'all', 'All Documents', 'bi bi-file-earmark-text',
 '["document_name","document_type","document_status","current_version","expiry_date","extension","owner"]',
 'document_name', 'ASC', 15, 1, 1, 'public', NULL, NULL, 1, 1),
(2079, 'drafts', 'Drafts', 'bi bi-pencil-square',
 '["document_name","document_type","current_version","expiry_date","extension","owner"]',
 'document_name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"document_status","operator":"equals","value":"draft"}]', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`          = VALUES(`label`),
    `icon_class`     = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `default_sort`   = VALUES(`default_sort`),
    `default_order`  = VALUES(`default_order`),
    `conditions`     = VALUES(`conditions`);
