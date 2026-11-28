-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Domain Module: Admin/MailReputation - Default DataGrid Filters (#58 & #59)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `co_owners`, `created_by`, `owner`)
VALUES
(58, 'all', 'All Reputation Rules', 'bi bi-shield-check',
 CONCAT('["name","target_type","target_value","effective_status","computed_status",',
   '"admin_override","incidents_window_count","last_incident_at","special_access"]'),
 'updated_at', 'DESC', 25, 1, 1, 'public', NULL, NULL, 1, 1),
(58, 'untrusted_or_blocked', 'Untrusted & Blocked', 'bi bi-shield-exclamation',
 CONCAT('["name","target_type","target_value","effective_status",',
   '"admin_override","incidents_window_count","last_incident_at"]'),
 'last_incident_at', 'DESC', 25, 0, 1, 'public',
 '[{"field":"effective_status","operator":"IN","value":["untrusted","blocked"]}]', NULL, 1, 1),
(59, 'all', 'All Reputation Events', 'bi bi-journal-medical',
 '["id","reputation_id","event_type","severity","summary","source_email","actor_user_id","occurred_at"]',
 'occurred_at', 'DESC', 25, 1, 1, 'public', NULL, NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`          = VALUES(`label`),
    `icon_class`     = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`);
