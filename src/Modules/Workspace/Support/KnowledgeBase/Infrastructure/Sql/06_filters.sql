-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/KnowledgeBase - Default Filters (Module 101)
-- ============================================================================

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `created_by`, `owner`)
VALUES
(101, 'all_kb_articles', 'All Articles', 'bi bi-journal-bookmark',
 '["article_no","title","category","article_status","visibility_scope","views_count","owner"]',
 'id', 'DESC', 15, 1, 1, 'public', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `conditions` = VALUES(`conditions`);
