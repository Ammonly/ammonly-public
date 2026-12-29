-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Documents - Default Filters (Module 79)
-- ============================================================================

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `created_by`, `owner`)
VALUES
(79, 'all', 'All Documents', 'bi bi-file-earmark-text',
 CONCAT('["document_name","document_type","document_status","current_version",',
   '"expiry_date","extension","owner","special_access"]'),
 'document_name', 'ASC', 15, 1, 1, 'public', NULL, 1, 1),
(79, 'my_documents', 'My Documents', 'bi bi-person-badge',
 CONCAT('["document_name","document_type","document_status","current_version",',
   '"expiry_date","extension","special_access"]'),
 'document_name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"owner","operator":"equals_current_user","value":""}]', 1, 1),
(79, 'drafts', 'Drafts', 'bi bi-pencil-square',
 CONCAT('["document_name","document_type","current_version",',
   '"expiry_date","extension","owner","special_access"]'),
 'document_name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"document_status","operator":"equals","value":"draft"}]', 1, 1),
(79, 'accepted', 'Accepted', 'bi bi-check2-all',
 CONCAT('["document_name","document_type","current_version",',
   '"expiry_date","extension","owner","special_access"]'),
 'document_name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"document_status","operator":"equals","value":"accepted"}]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `conditions` = VALUES(`conditions`);
