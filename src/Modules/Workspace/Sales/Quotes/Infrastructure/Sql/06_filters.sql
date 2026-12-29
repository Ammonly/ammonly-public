-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(66, 'all', 'All Quotes', 'bi bi-file-earmark-text',
 CONCAT('["quote_number","subject","quote_stage","category",',
   '"company_id","grand_total","currency","valid_until"]'),
 'id', 'DESC', 15, 1, 1, 'public', NULL, 1, 1),
(66, 'draft', 'Drafts', 'bi bi-pencil',
 CONCAT('["quote_number","subject","quote_stage","category",',
   '"company_id","grand_total","currency","valid_until"]'),
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"quote_stage","operator":"equals","value":"draft"}]', 1, 1),
(66, 'accepted', 'Accepted', 'bi bi-check-circle',
 CONCAT('["quote_number","subject","quote_stage","category",',
   '"company_id","grand_total","currency","valid_until"]'),
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"quote_stage","operator":"equals","value":"accepted"}]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`);
