-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Integrations - registry and security scanner drivers (picklist 182 integration_driver)
-- Driver keys used by shipped integration rows and `*RegistryDriver::DRIVER_KEY` constants.
-- ============================================================================

INSERT INTO `p_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `is_default`, `is_active`,
 `created_by`, `owner`)
VALUES
(9640, 182, 'gus_bir1', 'GUS BIR 1.1 (REGON Registry)', 82, 'secondary', 'bi bi-building', 0, 1, 1, 1),
(9641, 182, 'google_safe_browsing', 'Google Safe Browsing', 160, 'danger', 'bi bi-shield-check', 0, 1, 1, 1),
(9642, 182, 'virustotal', 'VirusTotal API v3 (Multi-Scanner)', 162, 'danger', 'bi bi-bug', 0, 1, 1, 1),
(9643, 182, 'urlhaus', 'URLhaus (Malware URL Checker)', 164, 'warning', 'bi bi-link-45deg', 0, 1, 1, 1),
(9644, 182, 'haveibeenpwned', 'Have I Been Pwned (Pwned Passwords)', 166, 'warning', 'bi bi-incognito', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `sort_order` = VALUES(`sort_order`);
