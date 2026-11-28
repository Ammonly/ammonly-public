-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/LogsAiChat (#143) - Fields & Filters Metadata
-- ============================================================================

INSERT INTO `p_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(14301, 143, 'telemetry', 'AI Interaction Telemetry', 'bi bi-stars', 10, 1, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `icon_class` = VALUES(`icon_class`);

INSERT INTO `p_core_field_records`
(`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `created_by`, `owner`)
VALUES
(143, 14301, 'id', 'laic.id', 'ID', 2003, 1, 1, 0, 0, 1, 1, 10, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(143, 14301, 'tier_code', 'laic.tier_code', 'Tier', 1001, 1, 1, 0, 0, 1, 1, 15, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'panel', NULL, 1, 1),
(143, 14301, 'human_user_id', 'laic.human_user_id', 'User', 7004, 1, 1, 0, 0, 1, 1, 20, NULL,
 'users', 'p_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1),
(143, 14301, 'ai_user_id', 'laic.ai_user_id', 'AI Agent', 7004, 1, 1, 0, 0, 1, 1, 25, NULL,
 'users', 'p_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1),
(143, 14301, 'integration_id', 'laic.integration_id', 'Integration', 7001, 1, 1, 0, 0, 1, 1, 30, NULL,
 'integrations', 'p_mod_integrations_records', 'id', 'name', NULL, NULL, NULL, NULL, NULL, 1, 1),
(143, 14301, 'model_identifier', 'laic.model_identifier', 'Model', 1001, 1, 1, 0, 0, 1, 1, 35, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(143, 14301, 'policy_outcome', 'laic.policy_outcome', 'Outcome', 8001, 1, 1, 0, 0, 1, 1, 40, 207,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'executed_get', NULL, 1, 1),
(143, 14301, 'http_method', 'laic.http_method', 'HTTP Method', 6001, 1, 1, 0, 0, 1, 1, 45, 187,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'GET', NULL, 1, 1),
(143, 14301, 'target_module', 'laic.target_module', 'Target Module', 1001, 1, 1, 0, 0, 1, 1, 50, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(143, 14301, 'context_module', 'laic.context_module', 'Page Context', 1001, 1, 1, 0, 0, 1, 1, 55, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(143, 14301, 'prompt_preview', 'laic.prompt_preview', 'Question Preview', 1001, 0, 1, 0, 0, 1, 1, 60, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(143, 14301, 'response_preview', 'laic.response_preview', 'Answer Preview', 1001, 0, 1, 0, 0, 1, 1, 65, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(143, 14301, 'total_tokens', 'laic.total_tokens', 'Total Tokens', 2001, 1, 1, 0, 0, 1, 1, 70, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1),
(143, 14301, 'duration_ms', 'laic.duration_ms', 'Duration (ms)', 2001, 1, 1, 0, 0, 1, 1, 75, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1),
(143, 14301, 'schema_hash', 'laic.schema_hash', 'Schema Hash', 1001, 0, 1, 0, 0, 1, 1, 80, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(143, 14301, 'request_id', 'laic.request_id', 'Request ID', 1001, 0, 1, 0, 0, 1, 1, 85, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(143, 14301, 'ip_address', 'laic.ip_address', 'IP Address', 1004, 1, 1, 0, 0, 1, 1, 90, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(143, 14301, 'created_at', 'laic.created_at', 'Executed At', 4002, 1, 1, 0, 0, 1, 1, 95, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(143, 14301, 'special_access', 'laic.special_access', 'Access', 6001, 1, 1, 0, 0, 1, 1, 960, 80,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
  `section_id` = VALUES(`section_id`),
  `label` = VALUES(`label`),
  `uitype_id` = VALUES(`uitype_id`),
  `picklist_id` = VALUES(`picklist_id`),
  `sort_order` = VALUES(`sort_order`);

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `co_owners`, `created_by`, `owner`)
VALUES
(143, 'all', 'All AI Interactions', 'bi bi-stars',
 CONCAT('["tier_code","human_user_id","ai_user_id","model_identifier","policy_outcome",',
        '"target_module","prompt_preview","total_tokens","duration_ms","created_at"]'),
 'id', 'DESC', 20, 1, 1, 'public', NULL, NULL, 1, 1),
(143, 'mutations', 'Mutations & Proposals', 'bi bi-shield-exclamation',
 CONCAT('["tier_code","human_user_id","ai_user_id","http_method","target_module",',
        '"policy_outcome","prompt_preview","created_at"]'),
 'id', 'DESC', 20, 0, 1, 'public',
 '[{"field":"http_method","operator":"!=","value":"GET"}]', NULL, 1, 1),
(143, 'blocked', 'Blocked & Errors', 'bi bi-shield-x',
 CONCAT('["tier_code","human_user_id","ai_user_id","policy_outcome","target_module",',
        '"prompt_preview","ip_address","created_at"]'),
 'id', 'DESC', 20, 0, 1, 'public',
 '[{"field":"policy_outcome","operator":"IN","value":["denied_schema","denied_cbac","error"]}]', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
  `label` = VALUES(`label`),
  `icon_class` = VALUES(`icon_class`),
  `visible_fields` = VALUES(`visible_fields`);
