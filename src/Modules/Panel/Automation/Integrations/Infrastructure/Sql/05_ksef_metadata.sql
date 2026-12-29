-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Integrations (#80) - KSeF 2.0 & Certificates Metadata (CRM)
-- Section 187 | Picklists 392..394 | Default environment = 'mock'
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(392, 80, 'ksef_environment_mode', 'KSeF Environment',
 'KSeF API v2 target environment (Mock local simulator by default)', 1, 1, 1, 1),
(393, 80, 'ksef_auth_method', 'KSeF Authentication Method',
 'Authentication credential type for KSeF API v2 challenge-redeem flow', 1, 1, 1, 1),
(394, 80, 'ksef_context_type', 'KSeF Context Identifier Type',
 'Taxpayer context discriminator for KSeF sessions and KOD II QR URLs', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `short_code`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
-- Picklist 392: ksef_environment_mode (default = mock)
(39201, 392, 'mock', 'MCK', 'Mock Simulator (Local Offline - Zero MF Traffic)',
 10, 'teal', 'bi bi-cpu', 1, 1, 1, 1),
(39202, 392, 'test', 'TST', 'MF Test Sandbox (api-test.ksef.mf.gov.pl)',
 20, 'info', 'bi bi-cone-striped', 0, 1, 1, 1),
(39203, 392, 'demo', 'DEM', 'MF Pre-Production Demo (api-demo.ksef.mf.gov.pl)',
 30, 'warning', 'bi bi-shield-exclamation', 0, 1, 1, 1),
(39204, 392, 'prod', 'PRD', 'MF Production (api.ksef.mf.gov.pl)',
 40, 'danger', 'bi bi-cloud-check-fill', 0, 1, 1, 1),

-- Picklist 393: ksef_auth_method
(39301, 393, 'token', 'TOK', 'KSeF Authorization Token (RSA-OAEP)',
 10, 'primary', 'bi bi-key-fill', 1, 1, 1, 1),
(39302, 393, 'certificate_xades', 'CRT', 'KSeF Certificate Type 1 (Authentication XAdES)',
 20, 'purple', 'bi bi-file-earmark-lock2', 0, 1, 1, 1),

-- Picklist 394: ksef_context_type
(39401, 394, 'Nip', 'NIP', 'Polish Tax ID (NIP)', 10, 'primary', 'bi bi-building', 1, 1, 1, 1),
(39402, 394, 'InternalId', 'IDW', 'KSeF Internal Unit ID (IDWew NIP-XXXXX)',
 20, 'info', 'bi bi-diagram-3', 0, 1, 1, 1),
(39403, 394, 'NipVatUe', 'VUE', 'EU Dual Prefix Context (NipVatUe)',
 30, 'teal', 'bi bi-globe-europe-africa', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(187, 80, 'ksef_v2', 'KSeF 2.0 & Certificates (CRM)', 'bi bi-qr-code-scan', 28, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = 28;

INSERT INTO `t1_core_field_records`
(`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `created_by`, `owner`)
VALUES
(80, 187, 'ksef_environment', 'integ.ksef_environment', 'KSeF Environment', 6001,
 1, 1, 0, 0, 0, 0, 300, 392, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'mock', NULL, 1, 1),
(80, 187, 'ksef_structure_id', 'integ.ksef_structure_id', 'Organization Branch (Optional)', 7001,
 1, 1, 0, 0, 0, 0, 305, NULL, 'system_structure', 't1_mod_structure_records', 'id', 'name',
 NULL, NULL, NULL, NULL, 'Leave empty for global CRM organization default', 1, 1),
(80, 187, 'ksef_context_type', 'integ.ksef_context_type', 'Context Identifier Type', 6001,
 1, 1, 0, 0, 0, 0, 310, 394, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Nip', NULL, 1, 1),
(80, 187, 'ksef_context_value', 'integ.ksef_context_value', 'Context Value (NIP / IDWew)', 1001,
 1, 1, 0, 0, 0, 0, 315, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 'Leave blank to use Issuing Structure NIP', 1, 1),
(80, 187, 'ksef_auth_method', 'integ.ksef_auth_method', 'Authentication Method', 6001,
 1, 1, 0, 0, 0, 0, 320, 393, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'token', NULL, 1, 1),
(80, 187, 'ksef_qr_base_url', 'integ.ksef_qr_base_url', 'QR Verification Portal Base URL', 1007,
 0, 0, 0, 0, 0, 0, 325, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 'e.g. https://qr-test.ksef.mf.gov.pl', 1, 1),
(80, 187, 'ksef_auth_cert_pem', 'integ.ksef_auth_cert_pem', 'Type 1 Auth Certificate (PEM)', 1030,
 0, 0, 0, 0, 0, 0, 330, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(80, 187, 'ksef_auth_private_key', 'integ.ksef_auth_private_key', 'Type 1 Auth Private Key (PEM)', 1030,
 0, 0, 0, 0, 0, 0, 335, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(80, 187, 'ksef_auth_cert_valid_to', 'integ.ksef_auth_cert_valid_to', 'Type 1 Certificate Valid Until', 4002,
 1, 1, 0, 0, 0, 0, 340, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(80, 187, 'ksef_offline_cert_pem', 'integ.ksef_offline_cert_pem', 'Type 2 Offline QR Certificate (PEM)', 1030,
 0, 0, 0, 0, 0, 0, 345, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(80, 187, 'ksef_offline_private_key', 'integ.ksef_offline_private_key', 'Type 2 Offline Private Key (PEM)', 1030,
 0, 0, 0, 0, 0, 0, 350, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(80, 187, 'ksef_offline_cert_serial', 'integ.ksef_offline_cert_serial', 'Type 2 Certificate Serial (HEX)', 1001,
 0, 1, 0, 0, 0, 0, 355, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(80, 187, 'ksef_offline_cert_valid_to', 'integ.ksef_offline_cert_valid_to', 'Type 2 Certificate Valid Until', 4002,
 1, 1, 0, 0, 0, 0, 360, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(80, 187, 'ksef_allow_production', 'integ.ksef_allow_production', 'Unlock Live MF Production Transmission', 5001,
 1, 1, 0, 0, 0, 0, 365, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1),
(80, 187, 'ksef_b2c_auto_send_policy', 'integ.ksef_b2c_auto_send_policy', 'Send B2C Consumer Invoices to KSeF', 5001,
 1, 1, 0, 0, 0, 0, 370, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1),
(80, 187, 'ksef_attachment_allowed', 'integ.ksef_attachment_allowed', 'e-US Structured Attachment Enabled', 5001,
 1, 1, 0, 0, 0, 0, 375, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `section_id` = VALUES(`section_id`),
    `label` = VALUES(`label`),
    `uitype_id` = VALUES(`uitype_id`),
    `picklist_id` = VALUES(`picklist_id`),
    `default_value` = VALUES(`default_value`),
    `sort_order` = VALUES(`sort_order`);

UPDATE `t1_mod_integrations_records`
SET `target_tiers` = 'workspace',
    `ksef_environment` = 'mock',
    `config_parameters` = CONCAT(
        '{"environment":"mock","send_person_invoices_to_ksef":false,',
        '"qr_base_url":"","offline24_enabled":true,"inbound_subject2_enabled":true,',
        '"timeout_seconds":15,"mock_mode":true}'
    )
WHERE `driver` = 'ksef_v2' AND `id` = 11;
