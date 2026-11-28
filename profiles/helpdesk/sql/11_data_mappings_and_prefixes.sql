-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Declarative Document Conversion Rules (#1019) & Module Prefixes (#34) [Helpdesk]
-- ============================================================================

INSERT INTO `h_core_data_mapping_records`
(`source_module_id`, `target_module_id`, `source_module_name`, `target_module_name`, `action_code`,
 `duplicate_guard_field`, `copy_inventory_items`, `default_target_values_json`, `source_post_update_json`,
 `mapping_name`, `mapping_rules`, `is_active`, `special_access`, `created_by`, `owner`)
VALUES
(2050, 2101, 'tickets', 'knowledge_base', 'kb_publish_from_ticket', NULL, 0,
 CONCAT('{"category":"troubleshooting","article_status":"published",',
        '"visibility_scope":"public_helpdesk","language_code":"en"}'),
 '{}',
 'Helpdesk Ticket to Knowledge Base Article',
 CONCAT('{"copy_inventory_items":false,"fields":[',
        '{"source_field":"subject","target_field":"title","type":"copy"},',
        '{"source_field":"description","target_field":"symptom_description","type":"copy"},',
        '{"source_field":"resolution_comment","target_field":"solution_content","type":"copy"},',
        '{"source_field":"tags","target_field":"tags","type":"copy"}]}'),
 1, 1, 1, 1),
(56, 2050, 'emails', 'tickets', 'webmail_create_record', 'ticket_id', 0,
 CONCAT('{"ticket_type":"incident","ticket_status":"verification",',
        '"category":"software","priority":"p3_medium","channel":"email"}'),
 '{"link_field":"ticket_id"}',
 'Email to Helpdesk Service Ticket',
 CONCAT('{"prefix_field":"ticket_no","email_link_field":"ticket_id","fields":[',
        '{"source_field":"subject","target_field":"subject","type":"copy"},',
        '{"source_field":"description","target_field":"description","type":"copy"},',
        '{"source_field":"company_id","target_field":"company_id","type":"copy"},',
        '{"source_field":"contract_id","target_field":"contract_id","type":"copy"},',
        '{"source_field":"priority","target_field":"priority","type":"copy"}]}'),
 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `source_module_name`         = VALUES(`source_module_name`),
    `target_module_name`         = VALUES(`target_module_name`),
    `action_code`                = VALUES(`action_code`),
    `duplicate_guard_field`      = VALUES(`duplicate_guard_field`),
    `copy_inventory_items`       = VALUES(`copy_inventory_items`),
    `default_target_values_json` = VALUES(`default_target_values_json`),
    `source_post_update_json`    = VALUES(`source_post_update_json`),
    `mapping_rules`              = VALUES(`mapping_rules`),
    `is_active`                  = VALUES(`is_active`);

INSERT IGNORE INTO `h_core_prefix_records`
(`module_id`, `field_id`, `name`, `prefix`, `postfix`, `pattern`,
 `leading_zeros`, `start_number`, `current_number`, `step`,
 `reset_frequency`, `is_active`, `status`, `special_access`, `created_by`, `owner`)
SELECT
    f.`module_id`,
    f.`id`,
    f.`label`,
    CASE m.`name`
        WHEN 'tickets' THEN 'T'
        WHEN 'contracts' THEN 'K'
        WHEN 'sold_items' THEN 'SI'
        WHEN 'documents' THEN 'D'
        WHEN 'companies' THEN 'F'
        WHEN 'work_time' THEN 'WT'
        WHEN 'knowledge_base' THEN 'KB'
        ELSE UPPER(LEFT(m.`name`, 2))
    END,
    '',
    '{PREFIX}{NUMBER}',
    5, 1, 1, 1, 'never', 1, 'active', 1, 1, 1
FROM `h_core_field_records` f
INNER JOIN `h_core_module_records` m ON m.`id` = f.`module_id`
WHERE f.`uitype_id` = 1005
   OR (m.`name` IN ('companies', 'documents') AND f.`field_key` = 'id');
