-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Integrations - AI Copilot & Schema Metadata (Module 80)
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(207, 143, 'ai_policy_outcome', 'AI Policy Outcome', 'Execution outcome of AI Copilot interaction', 1, 1, 1, 1),
(208, 80,  'ai_protocol_mode',  'AI Protocol Mode',  'Structured tool-calling wire protocol', 1, 1, 1, 1),
(209, 16,  'ai_visibility_scope', 'AI Bot Visibility Scope', 'Visibility rule for AI system user', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `is_default`, `is_active`,
 `created_by`, `owner`)
VALUES
(9615,  182, 'openai_compatible', 'OpenAI-Compatible REST (LM Studio / Ollama / vLLM / OpenAI)', 90,
 'purple', 'bi bi-stars', 0, 1, 1, 1),
(9616,  182, 'anthropic', 'Anthropic Claude Messages API', 92, 'warning', 'bi bi-chat-square-quote', 0, 1, 1, 1),
(9617,  182, 'gemini', 'Google Gemini generateContent API', 94, 'info', 'bi bi-gem', 0, 1, 1, 1),
(9628,  182, 'youtube_embed', 'YouTube Privacy-Enhanced Video Embed', 155, 'danger', 'bi bi-play-btn', 0, 1, 1, 1),
(9629,  182, 'google_tag', 'Google Tag & Tag Manager (GTM / GA4)', 156, 'info', 'bi bi-google', 0, 1, 1, 1),
(20701, 207, 'executed_get', 'Executed (Read)', 10, 'success', 'bi bi-check-circle', 1, 1, 1, 1),
(20702, 207, 'proposed_mutation', 'Proposed (Dry-Run)', 20, 'info', 'bi bi-shield-exclamation', 0, 1, 1, 1),
(20703, 207, 'confirmed_mutation', 'Confirmed & Applied', 30, 'primary', 'bi bi-check2-all', 0, 1, 1, 1),
(20704, 207, 'denied_schema', 'Blocked by AI Schema', 40, 'warning', 'bi bi-slash-circle', 0, 1, 1, 1),
(20705, 207, 'denied_cbac', 'Blocked by User CBAC', 50, 'danger', 'bi bi-shield-x', 0, 1, 1, 1),
(20706, 207, 'error', 'Execution / Upstream Error', 60, 'danger', 'bi bi-exclamation-octagon', 0, 1, 1, 1),
(20801, 208, 'openai_tools_strict', 'Strict Tool Calling (JSON Schema)', 10, 'primary', 'bi bi-braces', 1, 1, 1, 1),
(20802, 208, 'json_envelope_local', 'JSON Envelope (Local Small Models)', 20, 'teal', 'bi bi-cpu', 0, 1, 1, 1),
(20901, 209, 'follow_acl', 'Follow Users ACL Visibility', 10, 'primary', 'bi bi-shield-lock', 1, 1, 1, 1),
(20902, 209, 'tier_authenticated', 'All Authenticated Users on Tier', 20, 'success', 'bi bi-people', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
  `label` = VALUES(`label`), `color` = VALUES(`color`), `icon_class` = VALUES(`icon_class`),
  `sort_order` = VALUES(`sort_order`), `is_default` = VALUES(`is_default`);

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(186, 80, 'ai_copilot', 'AI Copilot & Schema', 'bi bi-stars', 25, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `icon_class` = VALUES(`icon_class`), `sort_order` = 25;

INSERT INTO `t1_core_field_records`
(`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `created_by`, `owner`)
VALUES
(80, 186, 'ai_user_id', 'integ.ai_user_id', 'Linked AI User', 7004, 1, 1, 0, 0, 0, 1, 200, NULL,
 'users', 't1_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1),
(80, 186, 'fallback_integration_id', 'integ.fallback_integration_id', 'Fallback AI Integration', 7001,
 1, 1, 0, 0, 0, 0, 205, NULL, 'integrations', 't1_mod_integrations_records', 'id', 'name',
 NULL, NULL, NULL, NULL, 'Optional backup LLM on same tier', 1, 1),
(80, 186, 'ai_model_identifier', 'integ.ai_model_identifier', 'Model Identifier', 1001,
 1, 1, 0, 0, 0, 0, 210, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 'e.g. qwen2.5-coder-32b-instruct / gpt-4.1-mini', 1, 1),
(80, 186, 'ai_protocol_mode', 'integ.ai_protocol_mode', 'Protocol Mode', 6001,
 1, 1, 0, 0, 0, 0, 215, 208, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'openai_tools_strict', NULL, 1, 1),
(80, 186, 'allow_private_network', 'integ.allow_private_network', 'Allow Private LAN / Localhost', 5001,
 1, 1, 0, 0, 0, 0, 220, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1),
(80, 186, 'hourly_requests_limit', 'integ.hourly_requests_limit', 'Hourly Requests Limit Override', 2001,
 1, 1, 0, 0, 0, 0, 225, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Uses parameter default', 1, 1),
(80, 186, 'daily_tokens_limit', 'integ.daily_tokens_limit', 'Daily Tokens Limit Override', 2001,
 1, 1, 0, 0, 0, 0, 230, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Uses parameter default', 1, 1),
(80, 186, 'max_context_turns', 'integ.max_context_turns', 'Max Context Turns Override', 2001,
 1, 1, 0, 0, 0, 0, 235, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Uses parameter default', 1, 1),
(80, 186, 'ai_schema_json', 'integ.ai_schema_json', 'AI Prompt & Schema Definition (JSON)', 8002,
 0, 0, 0, 0, 0, 0, 240, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(80, 186, 'ai_hard_policy_json', 'integ.ai_hard_policy_json', 'Hard Security Guardrails (JSON)', 8002,
 0, 0, 0, 0, 0, 0, 245, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(80, 186, 'ai_schema_customized', 'integ.ai_schema_customized', 'Custom Schema Lock', 5001,
 1, 1, 0, 0, 1, 1, 250, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
  `section_id` = VALUES(`section_id`),
  `label` = VALUES(`label`),
  `uitype_id` = VALUES(`uitype_id`),
  `picklist_id` = VALUES(`picklist_id`),
  `sort_order` = VALUES(`sort_order`),
  `placeholder` = VALUES(`placeholder`);

INSERT INTO `t1_mod_integrations_records`
(`id`, `name`, `driver`, `status`, `setup_status`, `integration_type`, `category`, `target_tiers`,
 `api_key`, `api_url`, `config_parameters`, `documentation_url`, `setup_guide`,
 `last_tested_at`, `last_test_status`, `last_test_response`, `created_by`, `owner`)
VALUES
(20, 'YouTube Privacy-Enhanced Video Embed', 'youtube_embed',
 'inactive', 'configured', 'sdk', 'ecommerce', 'all',
 NULL, 'https://www.youtube-nocookie.com/embed',
 '{"thumbnail_base_url":"https://i.ytimg.com/vi","autoplay_on_click":true}',
 'https://support.google.com/youtube/answer/171780',
 CONCAT('Disabled by default (zero external traffic). Activate on any tier to render ',
   '{{ video:youtube id="11_CHAR_ID" }} Lite Video Facades in Knowledge Base articles.'),
 NULL, 'pending', NULL, 1, 1),
(21, 'Google Tag & Tag Manager (GTM / GA4)', 'google_tag',
 'inactive', 'requires_configuration', 'sdk', 'ecommerce', 'all',
 NULL, 'https://www.googletagmanager.com',
 CONCAT('{"connect_origins":["https://www.google-analytics.com","https://analytics.google.com",',
   '"https://region1.google-analytics.com","https://stats.g.doubleclick.net"]}'),
 'https://developers.google.com/tag-platform/gtagjs',
 'Optional #80 override for Google Tag / Tag Manager plugin (or configure Tag ID directly in Plugins).',
 NULL, 'pending', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `driver` = VALUES(`driver`),
  `target_tiers` = VALUES(`target_tiers`),
  `api_url` = COALESCE(`api_url`, VALUES(`api_url`)),
  `documentation_url` = COALESCE(`documentation_url`, VALUES(`documentation_url`));
