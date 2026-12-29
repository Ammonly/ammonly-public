-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Tickets - Filters (Module 50)
-- ============================================================================

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `created_by`, `owner`)
VALUES
(50, 'all', 'All Tickets', 'bi bi-ticket-perforated',
 CONCAT('["subject","ticket_no","company_id","ticket_type","ticket_status",',
   '"priority","resolution_due","owner","special_access"]'),
 'id', 'DESC', 15, 1, 1, 'public', NULL, 1, 1),
(50, 'open', 'Open Tickets', 'bi bi-folder2-open',
 '["subject","ticket_no","company_id","ticket_status","priority","resolution_due","owner","special_access"]',
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"ticket_status","operator":"not_in","value":["closed"]}]', 1, 1),
(50, 'critical', 'Critical (P1)', 'bi bi-exclamation-octagon-fill',
 '["subject","ticket_no","company_id","ticket_status","resolution_due","owner","special_access"]',
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"priority","operator":"equals","value":"p1_critical"}]', 1, 1),
(50, 'favorites', 'My Favorites', 'bi bi-star-fill text-warning',
 '["is_favorite","ticket_no","subject","company_id","ticket_status","priority","created_at","special_access"]',
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"is_favorite","operator":"equals","value":"1"}]', 1, 1),
(50, 'pinned', 'Pinned', 'bi bi-pin-angle-fill text-primary',
 '["is_pinned","ticket_no","subject","company_id","ticket_status","priority","created_at","special_access"]',
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"is_pinned","operator":"equals","value":"1"}]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `conditions` = VALUES(`conditions`);
