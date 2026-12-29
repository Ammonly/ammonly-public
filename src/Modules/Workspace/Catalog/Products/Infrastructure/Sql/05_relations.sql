-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_relation_1m_records`
(`id`, `name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
(24, 'products_sold_items', 'Sold Items', 90, 92, 'product_id',
 NULL, '1:M', '["create","refresh"]', 1, 10, 1, 1)
ON DUPLICATE KEY UPDATE
    `name` = VALUES(`name`),
    `label` = VALUES(`label`),
    `target_module_id` = VALUES(`target_module_id`),
    `allowed_actions` = VALUES(`allowed_actions`);
