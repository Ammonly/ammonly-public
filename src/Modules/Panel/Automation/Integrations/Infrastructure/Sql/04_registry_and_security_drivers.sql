-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Integrations - registry and security scanner drivers (picklist 182 integration_driver)
-- Driver keys used by shipped integration rows and `*RegistryDriver::DRIVER_KEY` constants.
-- ============================================================================

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `is_default`, `is_active`,
 `created_by`, `owner`)
VALUES
(9640, 182, 'gus_bir1', 'GUS BIR 1.1 (REGON Registry)', 82, 'secondary', 'bi bi-building', 0, 1, 1, 1),
(9641, 182, 'google_safe_browsing', 'Google Safe Browsing', 160, 'danger', 'bi bi-shield-check', 0, 1, 1, 1),
(9642, 182, 'virustotal', 'VirusTotal API v3 (Multi-Scanner)', 162, 'danger', 'bi bi-bug', 0, 1, 1, 1),
(9643, 182, 'urlhaus', 'URLhaus (Malware URL Checker)', 164, 'warning', 'bi bi-link-45deg', 0, 1, 1, 1),
(9644, 182, 'haveibeenpwned', 'Have I Been Pwned (Pwned Passwords)', 166, 'warning', 'bi bi-incognito', 0, 1, 1, 1),
(9645, 182, 'caldav_carddav', 'CalDAV / CardDAV Groupware Server', 168, 'primary', 'bi bi-calendar2-check', 0, 1, 1, 1),
(9646, 182, 'eu_tedb_vat', 'European Commission TEDB (EU OSS VAT Rates)', 123, 'primary', 'bi bi-percent', 0, 1, 1, 1),
(9647, 182, 'mail_password_api', 'Mail Server Password Change HTTP API', 170, 'primary', 'bi bi-key', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `sort_order` = VALUES(`sort_order`);

INSERT INTO `t1_mod_integrations_records`
(`id`, `name`, `driver`, `status`, `setup_status`, `integration_type`, `category`, `target_tiers`,
 `api_key`, `api_url`, `config_parameters`, `documentation_url`, `setup_guide`,
 `last_tested_at`, `last_test_status`, `last_test_response`, `created_by`, `owner`)
VALUES
(20, 'CalDAV / CardDAV Groupware Synchronization', 'caldav_carddav',
 'inactive', 'requires_configuration', 'api', 'email', 'panel,workspace',
 NULL, NULL,
 '{"timeout_seconds":10,"calendar_collection":"Calendar/personal","contacts_collection":"Contacts/personal"}',
 NULL,
 CONCAT('Disabled by default (zero outbound DAV traffic). Configure the CalDAV/CardDAV server base URL ',
   'in Endpoint URL and per-user mailbox credentials in #57 Mailboxes before setting Status to Active.'),
 NULL, 'pending', NULL, 1, 1),
(21, 'European Commission TEDB - EU OSS VAT Rates', 'eu_tedb_vat',
 'inactive', 'configured', 'api', 'financial', 'panel,workspace,cms',
 NULL, 'https://ec.europa.eu/taxation_customs/tedb/ws/VatRetrievalService',
 '{"timeout_seconds":10,"auto_sync":false}',
 'https://ec.europa.eu/taxation_customs/tedb/vatSearchForm.html',
 CONCAT('Official keyless European Commission Taxes in Europe Database (TEDB) SOAP service for synchronizing ',
   'standard, reduced, super-reduced, and parking EU OSS VAT rates into #88 Taxes. Disabled by default.'),
 NULL, 'pending', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `driver` = VALUES(`driver`),
  `target_tiers` = VALUES(`target_tiers`),
  `setup_status` = IF(`setup_status` = 'configured', 'configured', VALUES(`setup_status`));

INSERT INTO `t2_mod_integrations_records`
(`id`, `name`, `driver`, `status`, `setup_status`, `integration_type`, `category`, `target_tiers`,
 `api_key`, `api_url`, `config_parameters`, `documentation_url`, `setup_guide`,
 `last_tested_at`, `last_test_status`, `last_test_response`, `created_by`, `owner`)
VALUES
(20, 'CalDAV / CardDAV Groupware Synchronization', 'caldav_carddav',
 'inactive', 'requires_configuration', 'api', 'email', 'panel,workspace',
 NULL, NULL,
 '{"timeout_seconds":10,"calendar_collection":"Calendar/personal","contacts_collection":"Contacts/personal"}',
 NULL,
 CONCAT('Disabled by default (zero outbound DAV traffic). Configure the CalDAV/CardDAV server base URL ',
   'in Endpoint URL and per-user mailbox credentials in #57 Mailboxes before setting Status to Active.'),
 NULL, 'pending', NULL, 1, 1),
(21, 'European Commission TEDB - EU OSS VAT Rates', 'eu_tedb_vat',
 'inactive', 'configured', 'api', 'financial', 'panel,workspace,cms',
 NULL, 'https://ec.europa.eu/taxation_customs/tedb/ws/VatRetrievalService',
 '{"timeout_seconds":10,"auto_sync":false}',
 'https://ec.europa.eu/taxation_customs/tedb/vatSearchForm.html',
 CONCAT('Official keyless European Commission Taxes in Europe Database (TEDB) SOAP service for synchronizing ',
   'standard, reduced, super-reduced, and parking EU OSS VAT rates into #88 Taxes. Disabled by default.'),
 NULL, 'pending', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `driver` = VALUES(`driver`),
  `target_tiers` = VALUES(`target_tiers`),
  `setup_status` = IF(`setup_status` = 'configured', 'configured', VALUES(`setup_status`));

INSERT INTO `t3_mod_integrations_records`
(`id`, `name`, `driver`, `status`, `setup_status`, `integration_type`, `category`, `target_tiers`,
 `api_key`, `api_url`, `config_parameters`, `documentation_url`, `setup_guide`,
 `last_tested_at`, `last_test_status`, `last_test_response`, `created_by`, `owner`)
VALUES
(21, 'European Commission TEDB - EU OSS VAT Rates', 'eu_tedb_vat',
 'inactive', 'configured', 'api', 'financial', 'panel,workspace,cms',
 NULL, 'https://ec.europa.eu/taxation_customs/tedb/ws/VatRetrievalService',
 '{"timeout_seconds":10,"auto_sync":false}',
 'https://ec.europa.eu/taxation_customs/tedb/vatSearchForm.html',
 CONCAT('Official keyless European Commission Taxes in Europe Database (TEDB) SOAP service for synchronizing ',
   'standard, reduced, super-reduced, and parking EU OSS VAT rates into #88 Taxes. Disabled by default.'),
 NULL, 'pending', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `driver` = VALUES(`driver`),
  `target_tiers` = VALUES(`target_tiers`),
  `setup_status` = IF(`setup_status` = 'configured', 'configured', VALUES(`setup_status`));
