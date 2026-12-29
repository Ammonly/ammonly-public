-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Reviews - Filters (Module 104)
-- ============================================================================

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `created_by`, `owner`)
VALUES
(104, 'all', 'All Reviews', 'bi bi-star-half',
 '["review_number","title","rating","review_status","product_id","author_name","owner","created_at"]',
 'created_at', 'DESC', 15, 1, 1, 'public', NULL, 1, 1),
(104, 'pending_moderation', 'Pending Moderation', 'bi bi-hourglass-split',
 '["review_number","title","rating","product_id","author_name","order_id","created_at"]',
 'created_at', 'ASC', 15, 0, 1, 'public',
 '[{"field":"review_status","operator":"equals","value":"pending"}]',
 1, 1),
(104, 'approved_reviews', 'Approved Reviews', 'bi bi-check-circle',
 '["review_number","title","rating","product_id","author_name","seller_reply_at","updated_at"]',
 'updated_at', 'DESC', 15, 0, 1, 'public',
 '[{"field":"review_status","operator":"equals","value":"approved"}]',
 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `default_sort` = VALUES(`default_sort`),
    `default_order` = VALUES(`default_order`),
    `conditions` = VALUES(`conditions`);
