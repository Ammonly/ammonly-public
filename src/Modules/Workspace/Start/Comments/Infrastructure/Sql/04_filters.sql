-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Module Comments (#85): Filters
-- ============================================================================

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`, `per_page`,
 `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(85, 'all', 'All Comments', 'bi bi-chat-dots',
 '["content","is_pinned","is_verified","target_module","target_record_id","owner","created_at"]', 'created_at', 'DESC',
 25, 1, 1, 'public', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`), `visible_fields` = VALUES(`visible_fields`);
