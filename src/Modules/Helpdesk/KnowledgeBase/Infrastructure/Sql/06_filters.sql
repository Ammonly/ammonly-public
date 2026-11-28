-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: KnowledgeBase - Default Filters (Module 2101)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `created_by`, `owner`)
VALUES
(2101, 'all_hd_kb_articles', 'All Articles', 'bi bi-journal-bookmark',
 '["article_no","title","category","article_status","views_count","helpful_yes_count"]',
 'id', 'DESC', 15, 1, 1, 'public', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `conditions` = VALUES(`conditions`);
