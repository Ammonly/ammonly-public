-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Tickets - Filters (Module 2050)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `co_owners`, `created_by`, `owner`)
VALUES
(2050, 'all', 'All Tickets', 'bi bi-ticket-perforated',
 '["ticket_no","subject","company_id","ticket_type","ticket_status","priority","resolution_due","owner"]',
 'id', 'DESC', 15, 1, 1, 'public', NULL, NULL, 1, 1),
(2050, 'open', 'Open Tickets', 'bi bi-folder2-open',
 '["ticket_no","subject","company_id","ticket_status","priority","resolution_due","owner"]',
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"ticket_status","operator":"not_in","value":["closed"]}]', NULL, 1, 1),
(2050, 'critical', 'Critical (P1)', 'bi bi-exclamation-octagon-fill',
 '["ticket_no","subject","company_id","ticket_status","resolution_due","owner"]',
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"priority","operator":"equals","value":"p1_critical"}]', NULL, 1, 1),
(2050, 'favorites', 'My Favorites', 'bi bi-star-fill text-warning',
 '["is_favorite","ticket_no","subject","company_id","ticket_status","priority","created_at"]',
 'id', 'DESC', 15, 0, 1, 'public',
 '[{"field":"is_favorite","operator":"equals","value":"1"}]', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`          = VALUES(`label`),
    `icon_class`     = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `default_sort`   = VALUES(`default_sort`),
    `default_order`  = VALUES(`default_order`),
    `conditions`     = VALUES(`conditions`);
