-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: KnowledgeBase - Fields (Module 2101)
-- ============================================================================

INSERT INTO `p_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`,
 `validation_rules`, `filter_options`, `default_value`, `placeholder`,
 `special_access`, `created_by`, `owner`)
VALUES
(2101, 'article_no', 'kb.article_no', 'Article Number', 1005,
 1, 1, 1, 1, 0, 1, 10, 21011, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '[auto]',
 1, 1, 1),
(2101, 'title', 'kb.title', 'Title', 1001,
 1, 1, 1, 0, 0, 0, 20, 21011, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(2101, 'parent_id', 'kb.parent_id', 'Parent Article', 7001,
 1, 1, 0, 0, 0, 0, 30, 21011, NULL, 'knowledge_base',
 'h_mod_knowledge_base_records', 'id', 'title', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(2101, 'category', 'kb.category', 'Category', 6001,
 1, 1, 1, 0, 0, 0, 40, 21011, 216, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'general', NULL,
 1, 1, 1),
(2101, 'article_status', 'kb.article_status', 'Status', 6001,
 1, 1, 1, 0, 0, 0, 50, 21011, 217, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'published', NULL,
 1, 1, 1),
(2101, 'language_code', 'kb.language_code', 'Language', 1001,
 1, 1, 0, 0, 0, 0, 60, 21011, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'pl', NULL,
 1, 1, 1),
(2101, 'tags', 'kb.tags', 'Tags', 6013,
 0, 1, 0, 0, 0, 0, 70, 21011, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),

-- Section 21012: Symptom & Cause
(2101, 'summary', 'kb.summary', 'Summary', 1002,
 0, 0, 0, 0, 0, 0, 110, 21012, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(2101, 'symptom_description', 'kb.symptom_description', 'Symptoms', 1002,
 0, 0, 0, 0, 0, 0, 120, 21012, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(2101, 'cause_description', 'kb.cause_description', 'Cause', 1002,
 0, 0, 0, 0, 0, 0, 130, 21012, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),

-- Section 21013: Solution
(2101, 'solution_content', 'kb.solution_content', 'Solution & Instructions', 1019,
 0, 0, 1, 0, 0, 0, 210, 21013, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),

-- Section 21014: System Information
(2101, 'id', 'kb.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, 21014, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(2101, 'views_count', 'kb.views_count', 'Views', 2001,
 1, 1, 0, 0, 0, 1, 902, 21014, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL,
 1, 1, 1),
(2101, 'helpful_yes_count', 'kb.helpful_yes_count', 'Helpful Votes (+)', 2001,
 1, 1, 0, 0, 0, 1, 904, 21014, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL,
 1, 1, 1),
(2101, 'owner', 'kb.owner', 'Author', 7004,
 1, 1, 0, 0, 0, 0, 910, 21014, NULL, 'users',
 'h_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(2101, 'created_at', 'kb.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 940, 21014, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(2101, 'updated_at', 'kb.updated_at', 'Updated At', 4002,
 1, 1, 1, 0, 1, 1, 950, 21014, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(2101, 'special_access', 'kb.special_access', 'Access', 6001,
 1, 1, 0, 0, 1, 1, 960, 21014, 80, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL,
 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `uitype_id` = VALUES(`uitype_id`),
    `picklist_id` = VALUES(`picklist_id`),
    `is_readonly` = VALUES(`is_readonly`),
    `sort_order` = VALUES(`sort_order`),
    `section_id` = VALUES(`section_id`);
