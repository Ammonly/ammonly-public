-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Integrations (#80) - TinyASR Local Voice-to-Text (CPU / WASM)
-- Shipped inactive by default; packs downloaded on demand or uploaded offline.
-- ============================================================================

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `is_default`, `is_active`,
 `created_by`, `owner`)
VALUES
(9657, 182, 'tinyasr_local', 'TinyASR Local Voice-to-Text (On-Device CPU / WASM)', 96, 'teal', 'bi bi-mic', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
  `label` = VALUES(`label`),
  `color` = VALUES(`color`),
  `icon_class` = VALUES(`icon_class`),
  `sort_order` = VALUES(`sort_order`);

INSERT INTO `t1_mod_integrations_records`
(`id`, `name`, `driver`, `status`, `setup_status`, `integration_type`, `category`, `target_tiers`,
 `api_key`, `api_url`, `config_parameters`, `documentation_url`, `setup_guide`,
 `last_tested_at`, `last_test_status`, `last_test_response`, `created_by`, `owner`)
VALUES
(24, 'TinyASR - Local Voice-to-Text (On-Device CPU / WASM)', 'tinyasr_local',
 'inactive', 'requires_configuration', 'sdk', 'ai_llm', 'panel,workspace,cms',
 NULL, 'https://huggingface.co/TelegramMessenger/TinyASR/resolve/main/models',
 CONCAT(
   '{"packs_ready":false,"default_language":"en","enabled_languages":[],',
   '"installed_packs":[],"cms_guest_forms":false,',
   '"surfaces":{"form_inputs":true,"textareas_and_notes":true,',
   '"rich_editors_and_mail":true,"chat_and_inquiries":true}}'
 ),
 'https://tinyasr.org/',
 CONCAT(
   'On-device quantized INT4 Zipformer speech-to-text running locally in the browser WebAssembly worker ',
   'with zero GPU and zero external cloud calls during dictation. Use the Voice Packs Manager above ',
   'to download or upload language packs (e.g. Polish, English) with 1 click and activate dictation.'
 ),
 NULL, 'pending', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `driver` = VALUES(`driver`),
  `integration_type` = VALUES(`integration_type`),
  `category` = VALUES(`category`),
  `target_tiers` = COALESCE(NULLIF(`target_tiers`, ''), VALUES(`target_tiers`)),
  `api_url` = COALESCE(NULLIF(`api_url`, ''), VALUES(`api_url`)),
  `documentation_url` = COALESCE(NULLIF(`documentation_url`, ''), VALUES(`documentation_url`));

INSERT INTO `t2_mod_integrations_records`
(`id`, `name`, `driver`, `status`, `setup_status`, `integration_type`, `category`, `target_tiers`,
 `api_key`, `api_url`, `config_parameters`, `documentation_url`, `setup_guide`,
 `last_tested_at`, `last_test_status`, `last_test_response`, `created_by`, `owner`)
VALUES
(24, 'TinyASR - Local Voice-to-Text (On-Device CPU / WASM)', 'tinyasr_local',
 'inactive', 'requires_configuration', 'sdk', 'ai_llm', 'panel,workspace,cms',
 NULL, 'https://huggingface.co/TelegramMessenger/TinyASR/resolve/main/models',
 CONCAT(
   '{"packs_ready":false,"default_language":"en","enabled_languages":[],',
   '"installed_packs":[],"cms_guest_forms":false,',
   '"surfaces":{"form_inputs":true,"textareas_and_notes":true,',
   '"rich_editors_and_mail":true,"chat_and_inquiries":true}}'
 ),
 'https://tinyasr.org/',
 CONCAT(
   'On-device quantized INT4 Zipformer speech-to-text running locally in the browser WebAssembly worker ',
   'with zero GPU and zero external cloud calls during dictation.'
 ),
 NULL, 'pending', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `driver` = VALUES(`driver`),
  `integration_type` = VALUES(`integration_type`),
  `category` = VALUES(`category`);

INSERT INTO `t3_mod_integrations_records`
(`id`, `name`, `driver`, `status`, `setup_status`, `integration_type`, `category`, `target_tiers`,
 `api_key`, `api_url`, `config_parameters`, `documentation_url`, `setup_guide`,
 `last_tested_at`, `last_test_status`, `last_test_response`, `created_by`, `owner`)
VALUES
(24, 'TinyASR - Local Voice-to-Text (On-Device CPU / WASM)', 'tinyasr_local',
 'inactive', 'requires_configuration', 'sdk', 'ai_llm', 'panel,workspace,cms',
 NULL, 'https://huggingface.co/TelegramMessenger/TinyASR/resolve/main/models',
 CONCAT(
   '{"packs_ready":false,"default_language":"en","enabled_languages":[],',
   '"installed_packs":[],"cms_guest_forms":false,',
   '"surfaces":{"form_inputs":true,"textareas_and_notes":true,',
   '"rich_editors_and_mail":true,"chat_and_inquiries":true}}'
 ),
 'https://tinyasr.org/',
 CONCAT(
   'On-device quantized INT4 Zipformer speech-to-text running locally in the browser WebAssembly worker ',
   'with zero GPU and zero external cloud calls during dictation.'
 ),
 NULL, 'pending', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `driver` = VALUES(`driver`),
  `integration_type` = VALUES(`integration_type`),
  `category` = VALUES(`category`);
